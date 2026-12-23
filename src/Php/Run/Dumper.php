<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/** Writes values as var_dump(), print_r() and var_export() do. */
final class Dumper
{
    /** @var array<int, true> the objects that are being written */
    private array $open = [];
    /** @var list<string> the arrays by reference that are being written */
    private array $openArrays = [];

    public function __construct(private readonly Interpreter $interpreter)
    {
    }

    public function dump(mixed $value, int $indent = 0, bool $isReference = false): string
    {
        $space = str_repeat(' ', $indent);
        $mark = $isReference ? '&' : '';
        if ($value instanceof Obj) {
            $class = $this->interpreter->classOf($value);
            if ($class->isEnum()) {
                return "{$space}{$mark}enum({$class->name}::{$value->props['name']})\n";
            }
            if (isset($this->open['debug'][spl_object_id($value)])) {
                return "{$space}*RECURSION*\n";
            }
            $this->open['debug'][spl_object_id($value)] = true;
            $isListed = $class->getMethod('dump_')?->class?->isStub === true || ($class->getMethod('__debugInfo')?->class->isStub ?? true) === false; // PHP writes the numbers of these as in an array
            try {
                $members = $this->members($value, true);
                $count = count(array_filter($members, static fn (array $member) => count($member) === 1));
                $text = "{$space}{$mark}" . ($value->instance !== null ? 'lazy proxy ' : ($value->laziness !== null && $value->lazy !== null ? "lazy {$value->laziness} " : '')) . 'object(' . (PHP_VERSION_ID < 80600 ? $this->nameOf($value) : $value->class) . ")#{$this->interpreter->numberOf($value)} ({$count}) {\n";
                foreach ($members as $key => $member) {
                    $text .= "{$space}  [" . ($isListed && is_int($key) ? $key : self::label($key, '"', ':', '"')) . "]=>\n";
                    $text .= count($member) === 1 ? $this->dump($member[0], $indent + 2, self::isReference($member, 0)) : "{$space}  uninitialized({$member[1]})\n";
                }
                return "{$text}{$space}}\n";
            } finally {
                unset($this->open['debug'][spl_object_id($value)]);
            }
        }
        if (is_array($value)) {
            if ($indent === 0 && $this->isPlain($value)) {
                return self::write('var_dump', $value);
            }
            $text = "{$space}{$mark}array(" . count($value) . ") {\n";
            foreach ($value as $key => $_) {
                $text .= "{$space}  [" . (is_int($key) ? $key : "\"{$key}\"") . "]=>\n" . $this->element($value, $key, fn (mixed $item, bool $isShared) => $this->dump($item, $indent + 2, $isShared), "{$space}  *RECURSION*\n");
            }
            return "{$text}{$space}}\n";
        }
        return $space . $mark . match (true) {
            $value === null => 'NULL',
            is_bool($value) => 'bool(' . ($value ? 'true' : 'false') . ')',
            is_int($value) => "int({$value})",
            is_float($value) => 'float(' . self::writeFloat($value) . ')',
            is_string($value) => 'string(' . strlen($value) . ") \"{$value}\"",
            Interpreter::isResource($value) => 'resource(' . $this->interpreter->resourceNumber($value) . ') of type (' . Network::nameType($value) . ')',
            default => throw $this->interpreter->unsupported('var_dump() of ' . get_debug_type($value) . ' is not supported'),
        } . "\n";
    }

    public function print(mixed $value, int $indent = 0): string
    {
        $space = str_repeat(' ', $indent);
        $items = [];
        if ($value instanceof Obj) {
            $class = $this->interpreter->classOf($value);
            $title = $class->isEnum() ? "{$class->name} Enum" . ($class->node instanceof Stmt\Enum_ && $class->node->scalarType !== null ? ":{$class->node->scalarType}" : '') : "{$this->nameOf($value)} Object";
            if (isset($this->open[spl_object_id($value)])) {
                return "{$title}\n *RECURSION*";
            }
            $this->open[spl_object_id($value)] = true;
            try {
                foreach ($this->members($value, true) as $key => $member) {
                    if (count($member) === 1) {
                        $items[] = '[' . self::label($key, '', ':', '') . '] => ' . $this->print($member[0], $indent + 8);
                    }
                }
            } finally {
                unset($this->open[spl_object_id($value)]);
            }
        } elseif (is_array($value)) {
            if ($indent === 0 && $this->isPlain($value)) {
                return self::write('print_r', $value);
            }
            $title = 'Array';
            foreach ($value as $key => $_) {
                $items[] = "[{$key}] => " . $this->element($value, $key, fn (mixed $item) => $this->print($item, $indent + 8), "Array\n *RECURSION*");
            }
        } else {
            return is_float($value) && is_nan($value) ? 'NAN' : $this->interpreter->toString($value);
        }
        return "{$title}\n{$space}(\n" . implode('', array_map(static fn (string $item) => "{$space}    {$item}\n", $items)) . "{$space})\n";
    }

    public function export(mixed $value, int $level = 1): string
    {
        $space = str_repeat(' ', $level - 1);
        $start = $level > 1 ? "\n{$space}" : '';
        if ($value instanceof Obj) {
            $class = $this->interpreter->classOf($value);
            if ($class->isEnum()) {
                return "{$start}\\{$class->name}::{$value->props['name']}";
            }
            if (isset($this->open['export'][spl_object_id($value)])) {
                $this->interpreter->warn('var_export does not handle circular references');
                return 'NULL';
            }
            $this->open['export'][spl_object_id($value)] = true;
            try {
                $isPlain = strcasecmp($class->name, 'stdClass') === 0;
                $text = $start . ($isPlain ? "(object) array(\n" : '\\' . (str_contains($value->class, "\0") ? $value->class : $this->nameOf($value)) . "::__set_state(array(\n");
                foreach ($this->members($value, false) as $key => $member) {
                    if (count($member) === 1) {
                        $name = is_int($key) ? "{$key}" : (string) substr($key, (int) strrpos("\0{$key}", "\0"));
                        $text .= "{$space}   " . (is_int($key) && !$isPlain ? $key : self::quote($name)) . ' => ' . $this->export($member[0], $level + 2) . ",\n";
                    }
                }
                return $text . $space . ($isPlain ? ')' : '))');
            } finally {
                unset($this->open['export'][spl_object_id($value)]);
            }
        }
        if (is_array($value)) {
            if ($level === 1 && $this->isPlain($value)) {
                return self::write('var_export', $value);
            }
            $text = "{$start}array (\n";
            foreach ($value as $key => $_) {
                $text .= "{$space}  " . (is_int($key) ? $key : self::quote($key)) . ' => ' . $this->element($value, $key, fn (mixed $item) => $this->export($item, $level + 2), null) . ",\n";
            }
            return "{$text}{$space})";
        }
        return is_string($value) ? self::quote($value) : var_export($value, true);
    }

    /**
     * Whether the host has all of an array as the program has it, so that it can write it too: it knows best which array is in itself.
     *
     * @param array<int|string, mixed> $value
     * @param array<string, true> $seen the references that were followed
     */
    private function isPlain(array $value, array &$seen = []): bool
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $reference = $this->interpreter->madeReferences ? \ReflectionReference::fromArrayElement($value, $key)?->getId() : null;
                if ($reference !== null) {
                    if (isset($seen[$reference])) {
                        continue;
                    }
                    $seen[$reference] = true;
                }
                if (!$this->isPlain($item, $seen)) {
                    return false;
                }
            } elseif ($item !== null && !is_scalar($item)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param 'var_dump'|'print_r'|'var_export' $function
     * @param array<int|string, mixed> $value
     */
    private static function write(string $function, array $value): string
    {
        ob_start();
        try {
            $function($value);
        } finally {
            $text = (string) ob_get_clean();
        }
        return $text;
    }

    /** One element, or $again when it is an array by reference that is being written already. */
    private function element(array &$array, int|string $key, \Closure $write, ?string $again): string
    {
        $reference = \ReflectionReference::fromArrayElement($array, $key)?->getId();
        if ($reference === null || !is_array($array[$key])) {
            return $write($array[$key], $reference !== null);
        }
        // An array that holds itself is the one at hand when what is in it is in it again.
        $isItself = array_key_exists($key, $array[$key]) && \ReflectionReference::fromArrayElement($array[$key], $key)?->getId() === $reference;
        if ($isItself || in_array($reference, $this->openArrays, true)) {
            if ($again === null) {
                $this->interpreter->warn('var_export does not handle circular references');
                return 'NULL';
            }
            return $again;
        }
        $this->openArrays[] = $reference;
        try {
            return $write($array[$key], true);
        } finally {
            array_pop($this->openArrays);
        }
    }

    private static function isReference(array &$array, int|string $key): bool
    {
        return \ReflectionReference::fromArrayElement($array, $key) !== null;
    }

    private static function quote(string $text): string
    {
        return "'" . str_replace("\0", "' . \"\\0\" . '", addcslashes($text, "'\\")) . "'";
    }

    /** What a message shows of a string. */
    public static function escape(string $text): string
    {
        return (string) preg_replace_callback('/[^\x20-\x7E]|\\\\/', static fn (array $match) => match ($match[0]) {
            "\n" => '\n',
            "\r" => '\r',
            "\t" => '\t',
            "\f" => '\f',
            "\v" => '\v',
            "\\" => '\\\\',
            "\e" => '\e',
            default => sprintf('\\x%02X', ord($match[0])),
        }, $text);
    }

    public static function writeFloat(float $value): string
    {
        return match (true) {
            is_nan($value) => 'NAN',
            is_infinite($value) => $value > 0 ? 'INF' : '-INF',
            $value === 0.0 => (string) $value,
            default => strtoupper((string) json_encode($value)),
        };
    }

    private function nameOf(Obj $object): string
    {
        return $this->interpreter->showClass($object->class);
    }

    /** The name of a member as `"name":protected` or `"name":"Class":private`, from the one that (array) gives. */
    private static function label(int|string $key, string $quote, string $separator, string $classQuote): string
    {
        if (is_int($key) || ($key[0] ?? '') !== "\0") {
            return "{$quote}{$key}{$quote}";
        }
        $name = substr($key, (int) strrpos($key, "\0") + 1);
        $owner = explode("\0", $key, 3)[1];
        return "{$quote}{$name}{$quote}{$separator}" . ($owner === '*' ? 'protected' : "{$classQuote}{$owner}{$classQuote}{$separator}private");
    }

    /**
     * What an object shows, by the names that (array) gives: each a list of its value, or [null, type] for a property without one.
     *
     * @return array<int|string, array{mixed}|array{null, string}>
     */
    private function members(Obj $object, bool $isDebug): array
    {
        $class = $this->interpreter->classOf($object);
        if ($object instanceof Lambda) {
            return array_map(static fn (mixed $value) => [$value], $isDebug ? $this->describeClosure($object) : []);
        }
        if ($object instanceof GeneratorObj) {
            return $isDebug && PHP_VERSION_ID >= 80400 ? ['function' => [$object->run->name]] : [];
        }
        if (!$isDebug && ($class->isA('ArrayObject') || $class->isA('ArrayIterator'))) {
            return array_map(static fn (mixed $value) => [$value], $this->interpreter->callMethod($object, 'cast_'));
        }
        $debug = $isDebug ? $class->getMethod('__debugInfo') : null;
        if ($debug !== null && $debug->class?->isStub !== true) {
            $shown = $this->interpreter->call($debug, [], $object, $class);
            if ($shown === null && PHP_VERSION_ID >= 80500) {
                $this->interpreter->deprecate("Returning null from {$this->interpreter->showClass($debug->class->name)}::__debugInfo() is deprecated, return an empty array instead");
            }
            if (!is_array($shown) && $shown !== null) {
                $this->interpreter->fail((PHP_VERSION_ID >= 80600 ? '__debugInfo' : '__debuginfo') . '() must return an array', null, null, E_ERROR);
            }
            return array_map(static fn (mixed $value) => [$value], $shown ?? []);
        }
        return $this->interpreter->listMembers($object, !$isDebug, isDebug: $isDebug);
    }

    /** @return array<string, mixed> */
    private function describeClosure(Lambda $closure): array
    {
        $shown = [];
        $function = $closure->function;
        $isWritten = !$closure->isMade();
        if (PHP_VERSION_ID >= ($isWritten ? 80400 : 80200)) {
            $shown = $isWritten ? ['name' => $function->name, 'file' => $function->file, 'line' => $function->getLine()] : ['function' => $closure->native ?? ($closure->invokes !== null ? 'Closure::__invoke' : null) ?? ($closure->magic !== null ? "{$closure->magic->name}::{$function->name}" : null) ?? ($function->class === null ? '' : "{$function->class->name}::") . $function->name];
        }
        $bound = $isWritten ? $closure->bound : [];
        if ($function->node instanceof Expr\ArrowFunction) {
            $bound = array_intersect_key($bound, array_flip(Program::findVariables($function->node)));
        }
        if ($this->interpreter->isCommandLine && $closure->native === null && $closure->invokes === null && $closure->magic === null) {
            $bound += $this->interpreter->showStatics($closure);
        }
        if ($bound !== []) {
            $shown['static'] = $bound;
        }
        if ($closure->object !== null) {
            $shown['this'] = $closure->object;
        }
        $parameters = $closure->native !== null && function_exists($closure->native)
            ? array_map(static fn (\ReflectionParameter $one) => [$one->getName(), $one->isPassedByReference(), $one->isOptional()], (new \ReflectionFunction($closure->native))->getParameters())
            : array_map(static fn (\PhpParser\Node\Param $one) => [$one->var instanceof Expr\Variable && is_string($one->var->name) ? $one->var->name : '', $one->byRef, $one->default !== null || $one->variadic], $function->params);
        if ($closure->magic !== null) {
            $parameters = $closure->isBare ? [] : [['arguments', false, true]];
        }
        for ($at = count($parameters) - 1, $isLast = true; $at >= 0; $at--) {
            // One before a parameter that must be given has to be given too.
            $isLast = $isLast && $parameters[$at][2];
            $parameters[$at][2] = $isLast;
        }
        foreach ($parameters as [$name, $byRef, $isOptional]) {
            $shown['parameter'][($byRef ? '&' : '') . "\${$name}"] = $isOptional ? '<optional>' : '<required>';
        }
        return $shown;
    }
}
