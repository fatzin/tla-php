<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** unserialize() for the objects of the interpreted program. It reads as PHP's own reader does, and stops at the same places. */
final class Unserializer
{
    private string $text = '';
    private int $at = 0;
    private int $end = 0;
    /** @var array<int, mixed> references to the places of the values that were read, by their numbers; without references in the text, only the objects */
    private array $slots = [];
    private int $count = 0;
    private bool $keepsPlaces = false;
    /** @var array<int, array{Obj, PropertyDef}> the typed property that a value is in */
    private array $owners = [];
    /** @var list<array{Obj, \Closure(): mixed}> what is still to be called: __wakeup() and __unserialize() */
    private array $delayed = [];
    /** @var array<string, true>|null */
    private ?array $allowed = null;
    private int $depth = 0;
    private int $most = 4096;

    public function __construct(private readonly Interpreter $interpreter)
    {
    }

    /** Whether the host could read a text wrongly: there is an object in it, or a reference to one. */
    public static function needs(string $text): bool
    {
        return preg_match('/(?:^|[;{}])[OCErRS]:/', $text) === 1;
    }

    /**
     * Calls the program. What it reads itself is a text of its own, unless it is a method of Serializable: that goes on with the numbers of this one.
     *
     * @param \Closure(): mixed $call
     */
    private function call(\Closure $call, bool $isShared = false): mixed
    {
        $natives = $this->interpreter->natives;
        [$saved, $natives->reader] = [$natives->reader, $isShared ? $this : null];
        try {
            return $call();
        } finally {
            $natives->reader = $saved;
        }
    }

    /**
     * @param array<string, mixed> $options
     * @return mixed the value, or false after a warning
     */
    public function read(string $text, array $options, bool $isNested = false): mixed
    {
        if ($text === '') {
            return false;
        }
        $saved = [$this->text, $this->at, $this->end, $this->allowed, $this->depth, $this->most];
        [$this->text, $this->at, $this->end] = [$text, 0, strlen($text)];
        if (!$isNested) {
            $this->most = $this->interpreter->isCommandLine ? (int) $this->interpreter->settings()->get('unserialize_max_depth') : 4096;
        }
        if (!$isNested) {
            $this->keepsPlaces = str_contains($text, 'R:');
            $this->interpreter->madeReferences = $this->interpreter->madeReferences || $this->keepsPlaces;
        }
        $value = null;
        $first = $this->count;
        try {
            $this->takeOptions($options);
            $isRead = $this->next($value);
            if ($this->bound !== null) {
                [$value, $this->bound] = [$this->slots[$this->bound], null];
            }
            if (!$isRead) {
                $value = null;
                foreach (array_keys($this->slots) as $number) {
                    if ($number >= $first) {
                        unset($this->slots[$number]);
                    }
                }
                $this->interpreter->warn("unserialize(): Error at offset {$this->at} of {$this->end} bytes");
            } elseif ($this->at < $this->end) {
                $this->interpreter->warn("unserialize(): Extra data starting at offset {$this->at} of {$this->end} bytes");
            }
        } catch (Thrown $thrown) {
            foreach ($isNested ? [] : $this->delayed as [$object]) {
                self::giveUp($object);
            }
            throw $thrown;
        } finally {
            [$this->text, $this->at, $this->end, $this->allowed, $this->depth, $this->most] = $saved;
        }
        if (!$isNested) {
            $this->slots = $this->owners = [];
            $this->callDelayed();
        }
        if (!$isRead) {
            $this->call($this->interpreter->destroyDue(...));
        }
        return $isRead ? $value : false;
    }

    /** @var list<array<int, mixed>> the texts that methods of PHP read in parts, with what was read before each */
    private array $opened = [];

    private function getCaller(): string
    {
        return $this->opened === [] ? 'unserialize' : $this->opened[count($this->opened) - 1][5];
    }

    /** What a method such as ArrayObject::unserialize() does with a text of several values: the numbers go on from one to the next. */
    public function readPart(string $what, string $text = '', string $caller = ''): mixed
    {
        switch ($what) {
            case 'open':
                $this->opened[] = [$this->text, $this->at, $this->end, $this->depth, $this->most, $caller];
                [$this->text, $this->at, $this->end] = [$text, 0, strlen($text)];
                if (count($this->opened) === 1 && $this->count === 0) {
                    $this->keepsPlaces = str_contains($text, 'R:');
                    $this->interpreter->madeReferences = $this->interpreter->madeReferences || $this->keepsPlaces;
                    $this->most = (int) $this->interpreter->settings()->get('unserialize_max_depth');
                }
                return null;
            case 'at':
                return $this->at;
            case 'back':
                $this->at--;
                return null;
            case 'peek':
                return $this->text[$this->at] ?? '';
            case 'skip':
                foreach (str_split($text) as $letter) {
                    if (($this->text[$this->at] ?? '') !== $letter) {
                        return false;
                    }
                    $this->at++;
                }
                return true;
            case 'next':
                $place = null;
                $isRead = $this->next($place);
                $value = $this->bound === null ? $place : $this->slots[$this->bound];
                $this->bound = null;
                return $isRead ? [$value] : null;
            case 'close':
                [$this->text, $this->at, $this->end, $this->depth, $this->most] = array_pop($this->opened);
                return null;
        }
        throw new \LogicException($what);
    }

    /** Whether nothing else reads with it, and it may do what is left. */
    public function end(): bool
    {
        if ($this->opened !== []) {
            return false;
        }
        $this->slots = $this->owners = [];
        $this->callDelayed();
        return true;
    }

    private function callDelayed(): void
    {
        $failure = null;
        foreach ($this->delayed as [$object, $call]) {
            if ($failure !== null) {
                self::giveUp($object);
                continue;
            }
            try {
                $this->call($call);
            } catch (Thrown $failure) {
                self::giveUp($object);
            }
        }
        $this->delayed = [];
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** An object that was never finished has no destructor to run. */
    private static function giveUp(mixed $object): void
    {
        if ($object instanceof MortalObj) {
            $object->isDestroyed = true;
        }
    }

    /** @param array<string, mixed> $options */
    private function takeOptions(array $options): void
    {
        $interpreter = $this->interpreter;
        $classes = $options['allowed_classes'] ?? null;
        if (array_key_exists('allowed_classes', $options) && !is_array($classes) && !is_bool($classes)) {
            throw $interpreter->error('TypeError', 'unserialize(): Option "allowed_classes" must be of type array|bool, ' . Types::nameOf($classes) . ' given');
        }
        if (is_array($classes) || $classes === false) {
            $this->allowed = [];
        }
        foreach (is_array($classes) ? $classes : [] as $name) {
            if (PHP_VERSION_ID >= 80400 && !is_string($name) && !$name instanceof Obj) {
                throw $interpreter->error('TypeError', 'unserialize(): Option "allowed_classes" must be an array of class names, ' . Types::nameOf($name) . ' given');
            }
            $name = $interpreter->toString($name);
            if (PHP_VERSION_ID >= 80400 && $name !== '' && !self::isClassName($name)) {
                throw $interpreter->error('ValueError', "unserialize(): Option \"allowed_classes\" must be an array of class names, \"" . strstr("{$name}\0", "\0", true) . '" given');
            }
            $this->allowed[strtolower($interpreter->isCommandLine ? $name : ltrim($name, '\\'))] = true;
        }
        if (array_key_exists('max_depth', $options)) {
            if (!is_int($options['max_depth'])) {
                throw $interpreter->error('TypeError', 'unserialize(): Option "max_depth" must be of type int, ' . Types::nameOf($options['max_depth']) . ' given');
            }
            if ($options['max_depth'] < 0) {
                throw $interpreter->error('ValueError', 'unserialize(): Option "max_depth" must be greater than or equal to 0');
            }
            [$this->most, $this->depth] = [$options['max_depth'], 0];
        }
    }

    private static function isClassName(string $name): bool
    {
        return preg_match('/^[a-zA-Z0-9_\x80-\xff\\\\]+$/D', $name) === 1;
    }

    /** @return array<int|string, string>|null what follows, if it has this form */
    private function match(string $pattern): ?array
    {
        return preg_match("/\\G{$pattern}/s", $this->text, $match, 0, $this->at) === 1 ? $match : null;
    }

    /** Reads a value into its place, and says whether there was one. */
    private function next(mixed &$place): bool
    {
        if ($this->at >= $this->end) {
            return false;
        }
        $kind = $this->text[$this->at];
        if ($kind === 'R') {
            return $this->nextReference($place);
        }
        $number = $this->count++;
        if ($this->keepsPlaces) {
            $this->slots[$number] = &$place;
        }
        switch ($kind) {
            case 'r':
                if (($match = $this->match('r:(\d+);')) === null) {
                    return false;
                }
                $this->at += strlen($match[0]);
                $id = (int) $match[1] - 1;
                if ($id >= $number || !($this->slots[$id] ?? null) instanceof Obj) {
                    return false;
                }
                $place = $this->slots[$id];
                return true;
            case 'a':
                if (($match = $this->match('a:(\d+):\{')) === null) {
                    return false;
                }
                $this->at += strlen($match[0]);
                $count = $this->toInt($match[1]);
                if ($count < 0 || $count > intdiv($this->end - $this->at, 2)) {
                    return false;
                }
                $place = [];
                return ($count === 0 || $this->nextItems($place, $count)) && $this->close();
            case 'O':
            case 'C':
                return $this->nextObject($place, $kind === 'C');
            case 'E':
                return $this->nextCase($place);
            case '}':
                $this->interpreter->warn("{$this->getCaller()}(): Unexpected end of serialized data");
                return false;
        }
        return $this->nextScalar($place);
    }

    private function nextReference(mixed &$place): bool
    {
        if (($match = $this->match('R:(\d+);')) === null) {
            return false;
        }
        $this->at += strlen($match[0]);
        $id = (int) $match[1] - 1;
        if (!array_key_exists($id, $this->slots)) {
            return false;
        }
        // The same place can have been written before, by the same key.
        $places = [&$this->slots[$id], &$place];
        if (\ReflectionReference::fromArrayElement($places, 0)?->getId() === \ReflectionReference::fromArrayElement($places, 1)?->getId()) {
            return false;
        }
        $this->bound = $id;
        return true;
    }

    /** The number of the value that the place that is being read must become a reference to. */
    private ?int $bound = null;

    private function toInt(string $digits): int
    {
        $value = (int) $digits;
        if (strlen(ltrim($digits, '+-0')) >= 19 && (string) (int) $digits !== (str_starts_with($digits, '-') ? '-' : '') . ltrim($digits, '+-0')) {
            $this->interpreter->warn('unserialize(): Numerical result out of range');
            return str_starts_with($digits, '-') ? PHP_INT_MIN : PHP_INT_MAX;
        }
        return $value;
    }

    private function nextScalar(mixed &$place): bool
    {
        if (($match = $this->match('(?:(N);|b:([01]);|i:([+-]?\d+);|d:(NAN|-?INF|[+-]?(?:\d*\.\d+|\d+\.\d*|\d+)(?:[eE][+-]?\d+)?);)')) !== null) {
            $this->at += strlen($match[0]);
            $place = match (count($match)) {
                2 => null,
                3 => $match[2] === '1',
                4 => $this->toInt($match[3]),
                default => match ($match[4]) {
                    'NAN' => NAN,
                    'INF' => INF,
                    '-INF' => -INF,
                    default => (float) $match[4],
                },
            };
            return true;
        }
        if (($match = $this->match('([sS]):(\d+):"')) === null) {
            return false;
        }
        $start = $this->at;
        $length = (int) $match[2];
        $from = $start + strlen($match[0]);
        if ($this->end - $from < $length) {
            $this->at = $start + 2;
            return false;
        }
        if ($match[1] === 'S') {
            $text = $this->unescape($from, $length);
            if ($text === null) {
                return false;
            }
        } else {
            $text = substr($this->text, $from, $length);
            $from += $length;
        }
        if (!$this->closeText($from, ';')) {
            return false;
        }
        $place = $text;
        if ($match[1] === 'S' && PHP_VERSION_ID >= 80400) {
            $this->interpreter->deprecate("unserialize(): Unserializing the 'S' format is deprecated");
        }
        return true;
    }

    /** The quote and the character after a text. */
    private function closeText(int $from, string $last): bool
    {
        foreach (['"', $last] as $wanted) {
            if (($this->text[$from] ?? '') !== $wanted) {
                $this->at = $from;
                return false;
            }
            $from++;
        }
        $this->at = $from;
        return true;
    }

    private function unescape(int &$from, int $length): ?string
    {
        $text = '';
        while (strlen($text) < $length) {
            $character = $this->text[$from] ?? null;
            if ($character === null) {
                return null;
            }
            if ($character === '\\') {
                $digits = substr($this->text, $from + 1, 2);
                if (!ctype_xdigit($digits) || strlen($digits) < 2) {
                    return null;
                }
                $character = chr((int) hexdec($digits));
                $from += 2;
            }
            $text .= $character;
            $from++;
        }
        return $text;
    }

    /** The key of an item. It has no number of its own. */
    private function nextKey(): int|string|null
    {
        if (!in_array($this->text[$this->at] ?? '', ['i', 's', 'S', 'N', 'b', 'd'], true)) {
            if (($this->text[$this->at] ?? '') === '}') {
                $this->interpreter->warn("{$this->getCaller()}(): Unexpected end of serialized data");
            } elseif (($match = $this->match('(?:[rR]:\d+;|a:\d+:\{)')) !== null) {
                $this->at += strlen($match[0]);
            }
            return null;
        }
        $key = null;
        if (!$this->nextScalar($key)) {
            return null;
        }
        return is_int($key) || is_string($key) ? $key : null;
    }

    private function goDown(): bool
    {
        if ($this->most > 0 && $this->depth >= $this->most) {
            $this->interpreter->warn("unserialize(): Maximum depth of {$this->most} exceeded. The depth limit can be changed using the max_depth unserialize() option or the unserialize_max_depth ini setting");
            return false;
        }
        $this->depth++;
        return true;
    }

    private function close(): bool
    {
        if (($this->text[$this->at] ?? '') !== '}') {
            return false;
        }
        $this->at++;
        return true;
    }

    /** Whether an item ended as it must when another one follows. */
    private function isSeparated(int $left): bool
    {
        if ($left > 0 && !in_array($this->text[$this->at - 1], [';', '}'], true)) {
            $this->at--;
            return false;
        }
        return true;
    }

    /** @param array<int|string, mixed> $items */
    private function nextItems(array &$items, int $count): bool
    {
        if (!$this->goDown()) {
            return false;
        }
        try {
            $bound = [];
            while ($count-- > 0) {
                $key = $this->nextKey();
                if ($key === null) {
                    return false;
                }
                if (isset($bound[$key])) {
                    unset($items[$key]);
                }
                $items[$key] = null;
                if (!$this->next($items[$key])) {
                    return false;
                }
                if ($this->bound !== null) {
                    unset($items[$key]);
                    $items[$key] = &$this->slots[$this->bound];
                    $this->bound = null;
                    $bound[$key] = true;
                }
                if (!$this->isSeparated($count)) {
                    return false;
                }
            }
            return true;
        } finally {
            $this->depth--;
        }
    }

    private function nextCase(mixed &$place): bool
    {
        $name = $this->nextName('E', ';', $after);
        if ($name === null) {
            return false;
        }
        $interpreter = $this->interpreter;
        if (!str_contains($name, ':')) {
            $interpreter->warn("unserialize(): Invalid enum name '{$name}' (missing colon)");
            return false;
        }
        [$enum, $case] = explode(':', $name, 2);
        if (!self::isClassName($enum)) {
            return false;
        }
        $class = $this->call(static fn () => $interpreter->findClass($enum));
        if ($class === null || !$class->isEnum()) {
            $interpreter->warn("unserialize(): Class '{$enum}' " . ($class === null ? 'not found' : 'is not an enum'));
            return false;
        }
        $this->at = $after;
        if (!array_key_exists($case, $class->cases)) {
            $interpreter->warn('unserialize(): ' . (isset($class->constants[$case]) ? "{$enum}::{$case} is not an enum case" : "Undefined constant {$enum}::{$case}"));
            return false;
        }
        $place = $interpreter->classConstant($class, $case);
        $this->slots[$this->count - 1] = $place;
        return true;
    }

    /** The name after the letter of an object, without going past it. */
    private function nextName(string $kind, string $last, ?int &$after): ?string
    {
        if (($match = $this->match("{$kind}:(\\d+):\"")) === null) {
            return null;
        }
        $length = (int) $match[1];
        $from = $this->at + strlen($match[0]);
        if ($length === 0 || $this->end - $from < $length) {
            $this->at += 2;
            return null;
        }
        $start = $this->at;
        if (!$this->closeText($from + $length, $last)) {
            return null;
        }
        [$after, $this->at] = [$this->at, $start];
        return substr($this->text, $from, $length);
    }

    /** @return ClassDef|false|null null for a class that is not there or not allowed, false when the text names none */
    private function findClass(string $name): ClassDef|false|null
    {
        $interpreter = $this->interpreter;
        if ($name[0] === "\0" || $name[0] === '\\') {
            return false;
        }
        if ($this->allowed !== null && !isset($this->allowed[strtolower($name)])) {
            return self::isClassName($name) ? null : false;
        }
        if (!self::isClassName($name)) {
            return false;
        }
        $class = $this->call(static fn () => $interpreter->findClass($name));
        if ($class === null && Program::isOfPhp($name)) {
            throw $interpreter->unsupported("The class {$name} of PHP is not modelled");
        }
        if ($class !== null) {
            return $class;
        }
        if (!$interpreter->isCommandLine) {
            throw $interpreter->unsupported("unserialize() of {$name}, a class that was not found, is not modelled");
        }
        $callback = (string) $interpreter->settings()->get('unserialize_callback_func');
        if ($callback === '') {
            return null;
        }
        $lambda = $interpreter->toLambda($callback);
        if ($lambda === null) {
            throw $interpreter->error('Error', "Invalid callback {$callback}, function \"{$callback}\" not found or invalid function name");
        }
        $lambda->dropNumber();
        $this->call(static fn () => $interpreter->callLambda($lambda, [$name], true));
        $class = $this->call(static fn () => $interpreter->findClass($name));
        if ($class === null) {
            $interpreter->warn("unserialize(): Function {$callback}() hasn't defined the class it was called for");
        }
        return $class;
    }

    private function nextObject(mixed &$place, bool $isCustom): bool
    {
        $interpreter = $this->interpreter;
        $name = $this->nextName($isCustom ? 'C' : 'O', ':', $after);
        $class = $name === null ? false : $this->findClass($name);
        if ($name === null || $class === false) {
            return false;
        }
        $this->at = $after - 2; // the quote
        $isWhole = $class !== null;
        $class ??= $interpreter->need('__PHP_Incomplete_Class');
        if (Serializer::isForbidden($class)) {
            throw $interpreter->error('Exception', "Unserialization of '{$interpreter->showClass($class->name)}' is not allowed");
        }
        if ($isCustom) {
            return $this->nextCustom($place, $class, $isWhole ? null : $name);
        }
        if ($this->at >= $this->end - 2) {
            $interpreter->warn('Bad unserialize data');
            return false;
        }
        $count = $this->nextCount();
        if ($count === null) {
            return false;
        }
        $reader = $isWhole ? $class->getMethod('__unserialize') : null;
        if ($reader === null && $class->isA('Serializable')) {
            $interpreter->warn("Erroneous data format for unserializing '{$class->name}'");
            return false;
        }
        if ($class->isAbstract()) {
            $interpreter->instantiate($class, []); // says why not
        }
        $object = $interpreter->allocate($class);
        $place = $object;
        $this->slots[$this->count - 1] = $object;
        if ($reader !== null || self::isDate($class)) {
            $data = [];
            if (!$this->nextItems($data, $count) || !$this->close()) {
                self::giveUp($object);
                return false;
            }
            $this->delayed[] = [$object, $reader !== null ? static fn () => $interpreter->callMethod($object, '__unserialize', [$data]) : fn () => $this->fillDate($object, $class, $data)];
            return true;
        }
        if ($class->isStub && $isWhole && !in_array($class->name, ['stdClass', '__PHP_Incomplete_Class'], true) && !$class->isA('Throwable')) {
            throw $interpreter->unsupported("unserialize() of {$name} is not modelled");
        }
        if (!$isWhole) {
            $object->props['__PHP_Incomplete_Class_Name'] = $name;
        }
        $wakes = $isWhole && $class->getMethod('__wakeup') !== null;
        if (!$this->nextProperties($object, $class, $count) || !$this->close()) {
            if ($wakes) {
                self::giveUp($object);
            }
            return false;
        }
        if ($wakes) {
            $this->delayed[] = [$object, static fn () => $interpreter->callMethod($object, '__wakeup')];
        }
        return true;
    }

    /** The number of members, and what must follow it. */
    private function nextCount(): ?int
    {
        $this->at += 2;
        $match = $this->match('[+-]?\d*');
        $this->at += strlen($match[0] ?? '');
        $count = $this->toInt($match[0] ?? '');
        if ($count < 0 || $count > $this->end - $this->at || ($this->text[$this->at] ?? '') !== ':') {
            return null;
        }
        if (($this->text[$this->at + 1] ?? '') !== '{') {
            $this->at++;
            return null;
        }
        $this->at += 2;
        return $count;
    }

    /** What a method of Serializable wrote: only that class can read it. */
    private function nextCustom(mixed &$place, ClassDef $class, ?string $missing): bool
    {
        $interpreter = $this->interpreter;
        $number = $this->count - 1;
        $this->at += 2;
        $match = $this->match('[+-]?\d*');
        $this->at += strlen($match[0] ?? '');
        $length = $this->toInt($match[0] ?? '');
        if ($this->end - $this->at < 2 || $this->text[$this->at] !== ':') {
            return false;
        }
        if ($this->text[$this->at + 1] !== '{') {
            $this->at++;
            return false;
        }
        $this->at += 2;
        $present = $this->end - $this->at;
        if ($length < 0 || $present <= $length) {
            $interpreter->warn("Insufficient data for unserializing - {$length} required, {$present} present");
            return false;
        }
        if ($this->text[$this->at + $length] !== '}') {
            $this->at += $length;
            return false;
        }
        if ($missing !== null || !$class->isA('Serializable')) {
            $interpreter->warn("Class {$class->name} has no unserializer");
            if ($missing === null && PHP_VERSION_ID >= 80600) {
                return false;
            }
            $place = $interpreter->allocate($class);
            if ($missing !== null) {
                $place->props['__PHP_Incomplete_Class_Name'] = $missing;
            }
        } else {
            $place = $interpreter->allocate($class);
            $object = $place;
            $this->slots[$number] ??= $place;
            $this->call(fn () => $interpreter->callMethod($object, 'unserialize', [substr($this->text, $this->at, $length)]), true);
        }
        $this->at += $length + 1;
        $this->slots[$number] ??= $place;
        return true;
    }

    /** The key in an object of the member that a text names, and its declaration. The visibility may have changed since it was written. */
    private function locate(Obj $object, ClassDef $class, string $label): array|false
    {
        $exact = null;
        foreach ($class->slots as $key => $def) {
            $written = match ($def->visibility) {
                'private' => "\0{$def->class->name}\0{$def->name}",
                'protected' => "\0*\0{$def->name}",
                default => $def->name,
            };
            if ($written === $label) {
                $exact = [$key, $def];
            }
        }
        if ($exact === null && preg_match('/^(?:\0([^\0]+)\0)?(.*)$/s', $label, $match) === 1) {
            if ($label !== '' && $label[0] === "\0" && $match[1] === '') {
                return false;
            }
            $def = $match[1] === '' || $match[1] === '*' || strcasecmp($match[1], $class->name) === 0 ? $class->properties[$match[2]] ?? null : null;
            if ($def !== null && !$def->isStatic && ($def->visibility !== 'private' || $def->class === $class)) {
                $exact = [(string) array_search($def, $class->slots, true), $def];
            }
        }
        if ($exact !== null && $exact[1]->hooks !== [] && !$exact[1]->isBacked) {
            $this->interpreter->warn("unserialize(): Cannot unserialize value for virtual property {$exact[1]->class->name}::\${$exact[1]->name}");
            return false;
        }
        return $exact ?? [$label, null];
    }

    private function nextProperties(Obj $object, ClassDef $class, int $count): bool
    {
        if (!$this->goDown()) {
            return false;
        }
        $interpreter = $this->interpreter;
        try {
            $bound = [];
            while ($count-- > 0) {
                $label = $this->nextKey();
                $found = $label === null ? false : $this->locate($object, $class, (string) $label);
                if ($found === false) {
                    return false;
                }
                [$key, $def] = $found;
                if ($def === null && !array_key_exists($key, $object->props)) {
                    $plain = (string) preg_replace('/^\0[^\0]*\0/', '', $key);
                    if ($class->node instanceof \PhpParser\Node\Stmt\Class_ && $class->node->isReadonly()) {
                        throw $interpreter->error('Error', "Cannot create dynamic property {$class->name}::\${$plain}");
                    }
                    if ($interpreter->isCommandLine && $class->name !== '__PHP_Incomplete_Class' && !$interpreter->allowsDynamic($class)) {
                        $interpreter->deprecate("Creation of dynamic property {$class->name}::\${$plain} is deprecated");
                    }
                    if (!$interpreter->isCommandLine) {
                        $key = $plain;
                    }
                }
                if (isset($bound[$key]) || !$this->keepsPlaces) {
                    unset($object->props[$key]);
                }
                $object->props[$key] = null;
                $number = $this->count;
                if (!$this->next($object->props[$key])) {
                    return false;
                }
                $isBound = $this->bound !== null;
                if ($isBound) {
                    $number = $this->bound;
                    $bound[$key] = true;
                    unset($object->props[$key]);
                    $object->props[$key] = &$this->slots[$number];
                    $this->bound = null;
                }
                if ($def?->type !== null) {
                    $this->checkType($object, $class, $def, $key, $isBound ? $this->owners[$number] ?? null : null);
                    $this->owners[$number] ??= [$object, $def];
                    if ($isBound) {
                        $interpreter->watchReference($object, (string) $key);
                    }
                }
                if ($isBound && isset($this->owners[$number])) {
                    $interpreter->watchReference($this->owners[$number][0], $this->owners[$number][1]->name);
                }
                if (!$this->isSeparated($count)) {
                    return false;
                }
            }
            return true;
        } finally {
            $this->depth--;
        }
    }

    /** @param array{Obj, PropertyDef}|null $owner another property with a type that has the same value by reference */
    private function checkType(Obj $object, ClassDef $class, PropertyDef $def, string $key, ?array $owner): void
    {
        $value = $object->props[$key];
        [$fits, $converted] = $this->interpreter->types->convert($def->type, $value, true, $def->class, $class);
        if ($fits && $converted === $value) {
            return;
        }
        if ($fits && $owner === null) {
            $object->props[$key] = $converted;
            return;
        }
        unset($object->props[$key]);
        throw $this->interpreter->error('TypeError', $fits && $owner !== null
            ? 'Reference with value of type ' . Types::nameOf($value) . " held by property {$owner[1]->class->name}::\${$owner[1]->name} of type " . Types::writeOf($owner[1]) . " is not compatible with property {$def->class->name}::\${$def->name} of type " . Types::writeOf($def)
            : 'Cannot assign ' . Types::nameOf($value) . " to property {$def->class->name}::\${$def->name} of type " . Types::writeOf($def));
    }

    private static function isDate(ClassDef $class): bool
    {
        return $class->isA('DateTimeInterface') || $class->isA('DateTimeZone');
    }

    /** @param array<int|string, mixed> $data */
    private function fillDate(Obj $object, ClassDef $class, array $data): void
    {
        $interpreter = $this->interpreter;
        $kind = $class->isA('DateTimeZone') ? 'DateTimeZone' : ($class->isA('DateTime') ? 'DateTime' : 'DateTimeImmutable');
        try {
            if (!is_string($data['timezone'] ?? null) || !is_int($data['timezone_type'] ?? null) || ($kind !== 'DateTimeZone' && !is_string($data['date'] ?? null))) {
                throw $interpreter->error('Error', '');
            }
            $zone = $interpreter->instantiate($interpreter->need('DateTimeZone'), [$data['timezone']]);
            $made = $kind === 'DateTimeZone' ? $zone : $interpreter->instantiate($interpreter->need($kind), [$data['date'], $zone]);
        } catch (Thrown) {
            throw $interpreter->error('Error', "Invalid serialization data for {$kind} object");
        }
        $object->props = $made->props + $object->props;
        unset($data['date'], $data['timezone_type'], $data['timezone']);
        foreach ($data as $label => $value) {
            $found = $this->locate($object, $class, (string) $label);
            if ($found !== false) {
                $object->props[$found[0]] = $value;
            }
        }
    }
}
