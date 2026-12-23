<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/**
 * Classes of PHP whose work the host does, for a program on the command line. An object of the
 * program holds one of the host; its identity, its subclass and its own properties stay here.
 * The host only ever runs the methods of the classes and the functions that are listed here.
 *
 * A scenario and a checked class have only NUMBER of them. It never changes, so that the copies
 * of an object in many states may hold the same one of the host, and its value says all of it.
 */
final class HostObjects
{
    public const string NUMBER = 'BcMath\\Number';
    private const array CLASSES = [
        'DateTimeInterface', 'DateTime', 'DateTimeImmutable', 'DateTimeZone', 'DateInterval', 'DatePeriod', 'InternalIterator', self::NUMBER,
        'Random\\Randomizer', 'Random\\Engine\\Mt19937', 'Random\\Engine\\PcgOneseq128XslRr64', 'Random\\Engine\\Xoshiro256StarStar', 'Random\\Engine\\Secure', 'DeflateContext', 'InflateContext',
        'Uri\\Rfc3986\\Uri', 'Uri\\WhatWg\\Url', 'HashContext',
    ];
    /** Functions that take or give such objects, or that depend on the clock, the time zone or the random numbers of the host. */
    private const string FUNCTIONS = 'date_create date_create_immutable date_create_from_format date_create_immutable_from_format date_get_last_errors date_format date_modify date_add date_sub date_timezone_get date_timezone_set date_offset_get date_diff date_time_set date_date_set date_isodate_set date_timestamp_set date_timestamp_get timezone_open timezone_name_get timezone_name_from_abbr timezone_offset_get timezone_transitions_get timezone_location_get timezone_abbreviations_list timezone_version_get timezone_identifiers_list date_interval_create_from_date_string date_interval_format date_sunrise date_sunset date_sun_info strftime gmstrftime date gmdate idate getdate localtime mktime gmmktime strtotime date_parse date_parse_from_format date_default_timezone_get date_default_timezone_set time microtime hrtime gettimeofday mt_srand srand mt_rand rand random_int random_bytes lcg_value array_rand shuffle str_shuffle uniqid mb_language mb_http_input mb_http_output mb_detect_order mb_parse_str mb_output_handler mb_get_info mb_regex_encoding mb_ereg mb_eregi mb_ereg_replace mb_eregi_replace mb_split mb_ereg_match mb_ereg_search mb_ereg_search_pos mb_ereg_search_regs mb_ereg_search_init mb_ereg_search_getregs mb_ereg_search_getpos mb_ereg_search_setpos mb_regex_set_options deflate_init deflate_add inflate_init inflate_add inflate_get_status inflate_get_read_len hash_init hash_update hash_final hash_copy';
    /** What an interval has as properties, although its class declares none. */
    private const array INTERVAL = ['y', 'm', 'd', 'h', 'i', 's', 'f', 'invert', 'days', 'from_string', 'date_string'];

    /** @var array<string, int>|null */
    private static ?array $functions = null;
    /** @var array<string, string>|null the names of the classes by lowercase name */
    private static ?array $names = null;
    /** @var \WeakMap<object, \WeakReference<Obj>> the object of the program that holds each one of the host */
    private \WeakMap $holders;

    public function __construct(private readonly Interpreter $interpreter)
    {
        $this->holders = new \WeakMap();
        $this->engines = new \WeakMap();
        $this->parts = new \WeakMap();
    }

    /** The name of a class that the host has and runs here, or null. */
    public static function findClass(string $name): ?string
    {
        if (self::$names === null) {
            self::$names = [];
            foreach (self::CLASSES as $class) {
                if (class_exists($class, false) || interface_exists($class, false)) {
                    self::$names[strtolower($class)] = $class;
                }
            }
        }
        return self::$names[strtolower($name)] ?? null;
    }

    /** Whether the program made a number of BcMath. */
    public bool $hasNumbers = false;

    /** Whether there is a number of BcMath in a value, however deep. */
    public static function holdsNumbers(mixed $value, array &$seen = [], int $depth = 0): bool
    {
        if (self::isNumber($value)) {
            return true;
        }
        if ($value instanceof Obj) {
            if (isset($seen[$id = spl_object_id($value)])) {
                return false;
            }
            $seen[$id] = true;
            $value = $value->props;
        }
        foreach (is_array($value) && $depth < 100 ? $value : [] as $item) {
            if ((is_array($item) || $item instanceof Obj) && self::holdsNumbers($item, $seen, $depth + 1)) {
                return true;
            }
        }
        return false;
    }

    /** Whether an object is a number of BcMath. */
    public static function isNumber(mixed $value): bool
    {
        return $value instanceof Obj && $value->host !== null && $value->class === self::NUMBER;
    }

    /** What empty() says of a property of a number: for `value` PHP looks at the amount, so that '0.00' is empty too. */
    public static function isEmpty(Obj $number, string $name): bool
    {
        return empty($number->host->$name);
    }

    /**
     * All that there is to know of a number, for a state. It is the text and not the amount: 1.0 and 1.00 are equal
     * for `==`, but they show differently, and 1.0 / 3 has 11 digits where 1.00 / 3 has 12, so what comes later may
     * differ too. Taking the state with one of them for the state with the other would hide a bug that only the
     * second leads to. The scale needs no place of its own: it is the number of digits after the point in the text.
     */
    public static function writeNumber(Obj $number): string
    {
        return $number->host instanceof \BcMath\Number ? $number->host->value : throw new \LogicException("{$number->class} is no number");
    }

    /** What writeNumber() wrote, as a number again. */
    public static function readNumber(string $text, Interpreter $interpreter): Obj
    {
        return $interpreter->instantiate($interpreter->need(self::NUMBER), [$text]);
    }

    public static function hasFunction(string $name): bool
    {
        self::$functions ??= array_flip(explode(' ', self::FUNCTIONS));
        return isset(self::$functions[$name]) && function_exists($name);
    }

    /** Where the declaration of such a class is said to be. */
    public static function getFile(string $class): string
    {
        return Program::getStubDirectory() . '/host/' . str_replace('\\', '.', $class) . '.php';
    }

    public static function isFile(string $file): bool
    {
        return str_starts_with($file, Program::getStubDirectory() . '/host/');
    }

    // Declarations

    /** The declaration of a class as PHP code, with methods that do nothing. */
    public static function declareClass(string $name): string
    {
        $class = new \ReflectionClass($name);
        $body = '';
        foreach ($class->getReflectionConstants() as $constant) {
            if ($constant->getDeclaringClass()->name === $name) {
                $body .= self::writeAttributes($constant) . '    ' . ($constant->isFinal() ? 'final ' : '') . 'const ' . $constant->getName() . ' = ' . var_export($constant->getValue(), true) . ";\n";
            }
        }
        foreach ($class->getProperties() as $property) {
            $body .= '    public ' . ($property->isReadOnly() && !$class->isReadOnly() ? 'readonly ' : '') . self::writeType($property->getType()) . " \${$property->getName()};\n";
        }
        foreach ($class->getMethods() as $method) {
            $parameters = array_map(self::writeParameter(...), $method->getParameters());
            $type = $method->getReturnType() ?? $method->getTentativeReturnType();
            $body .= self::writeAttributes($method) . '    ' . ($method->isFinal() ? 'final ' : '') . ($method->isPrivate() ? 'private ' : 'public ') . ($method->isStatic() ? 'static ' : '') . "function {$method->getName()}(" . implode(', ', $parameters) . ')' . ($type === null ? '' : ': ' . self::writeType($type)) . ($class->isInterface() ? ";\n" : " {}\n");
        }
        $position = strrpos($name, '\\');
        $interfaces = array_filter($class->getInterfaceNames(), static fn (string $one) => array_filter($class->getInterfaces(), static fn (\ReflectionClass $other) => $other->name !== $one && $other->implementsInterface($one)) === []);
        return '<?php ' . ($position === false ? '' : 'namespace ' . substr($name, 0, $position) . ';') . "\n"
            . ($class->isFinal() ? 'final ' : '') . ($class->isReadOnly() ? 'readonly ' : '') . ($class->isInterface() ? 'interface ' : 'class ') . $class->getShortName()
            . ($interfaces === [] ? '' : ' implements \\' . implode(', \\', $interfaces)) . "\n{\n{$body}}\n";
    }

    private static function writeAttributes(\ReflectionClassConstant|\ReflectionMethod $of): string
    {
        $text = '';
        foreach ($of->getAttributes() as $attribute) {
            $arguments = [];
            foreach ($attribute->getArguments() as $key => $value) {
                $arguments[] = (is_string($key) ? "{$key}: " : '') . var_export($value, true);
            }
            $text .= "    #[\\{$attribute->getName()}(" . implode(', ', $arguments) . ")]\n";
        }
        return $text;
    }

    private static function writeType(?\ReflectionType $type): string
    {
        return (string) preg_replace_callback('/[\w\\\\]+/', static fn (array $match) => class_exists($match[0]) || interface_exists($match[0]) ? "\\{$match[0]}" : $match[0], (string) $type);
    }

    private static function writeParameter(\ReflectionParameter $parameter): string
    {
        $default = '';
        if ($parameter->isDefaultValueAvailable()) {
            $default = ' = ' . ($parameter->isDefaultValueConstant() ? '\\' . ltrim((string) $parameter->getDefaultValueConstantName(), '\\') : (is_object($value = $parameter->getDefaultValue()) ? '\\' . $value::class . "::{$value->name}" : var_export($value, true)));
        } elseif ($parameter->isOptional() && !$parameter->isVariadic()) {
            $default = ' = null';
        }
        return trim(self::writeType($parameter->getType()) . ' ') . ($parameter->isPassedByReference() ? ' &' : ' ') . ($parameter->isVariadic() ? '...' : '') . "\${$parameter->getName()}{$default}";
    }

    // Calls

    /** @param array<int|string, mixed> $args */
    public function call(FunctionDef $method, array $args, ?Obj $object, ?ClassDef $static, bool $isLenient = false): mixed
    {
        $class = self::findClass($method->class->name ?? '') ?? throw new \LogicException("No class of the host has {$method->name}()");
        $name = $method->name;
        $lower = strtolower($name);
        $makes = str_starts_with($lower, 'createfrom') && $class !== 'DateInterval';
        if ($makes && $static?->isAbstract() === true) {
            throw $this->interpreter->error('Error', "Cannot instantiate abstract class {$static->name}");
        }
        $objects = array_values(array_filter([$object, ...array_values($args)], static fn (mixed $one) => $one instanceof Obj));
        return $this->interpreter->runNative($name, $args, [$class, $method->isStatic ? '::' : '->'], fn (bool $isStrict) => $this->name($objects, $lower === 'getiterator', function () use ($class, $name, $lower, &$args, $object, $static, $makes, $isStrict): mixed {
            if ($class !== self::NUMBER && ($class !== 'DatePeriod' || $lower !== '__construct') && array_is_list($args)) {
                $args = $this->interpreter->natives->check("{$class}::{$name}", $args, $isStrict, new \ReflectionMethod($class, $name));
            }
            $isRaw = in_array($lower, ['shufflearray', 'pickarraykeys'], true);
            $given = array_map(fn (mixed $value) => $isRaw && is_array($value) ? $value : $this->toHost($value), $args);
            if ($class === self::NUMBER) {
                return $this->callNumber($name, $args, $given, $object, $isStrict);
            }
            if ($class === 'Uri\\WhatWg\\Url' && ($place = ['parse' => 2, '__construct' => 2, 'resolve' => 1][$lower] ?? null) !== null) {
                return $this->interpreter->limitMemory($args, function () use ($class, $name, &$args, $given, $place, $object, $isStrict): mixed {
                    return $this->findErrors($class, $name, $args, $given, $place, $object, $isStrict);
                });
            }
            if ($object === null) {
                $do = static fn () => $isStrict ? $class::$name(...$given) : Weak::callMethod($class, $name, $given);
                return $this->fromHost(str_starts_with($class, 'Uri\\') ? $this->interpreter->limitMemory($args, $do) : $do(), $makes ? $static : null);
            }
            $isFinal = (new \ReflectionClass($class))->isFinal();
            if ($lower === '__construct' && $object->host === null && $isFinal) {
                $do = static fn () => $isStrict ? new $class(...$given) : Weak::make($class, $given);
                $this->attach($object, str_starts_with($class, 'Uri\\') ? $this->interpreter->limitMemory($args, $do) : $do());
                return null;
            }
            if ($lower === '__unserialize') {
                $this->restore($object, $class, $args[0] ?? $args['data'], $isFinal);
                return null;
            }
            $host = $this->getHost($object);
            $do = static fn () => $isStrict ? $host->$name(...$given) : Weak::callMethod($host, $name, $given);
            $result = str_starts_with($class, 'Uri\\') ? $this->interpreter->limitMemory([], $do, $host instanceof \Uri\Rfc3986\Uri && strlen($host->toRawString()) >= 1 << 16) : $do();
            if ($lower === '__construct') {
                $this->keepParts($object);
            }
            if ($lower === '__serialize') {
                return $this->fromHost($result) + array_map(static fn (array $member) => $member[0], array_filter($this->interpreter->listMembers($object, false, false), static fn (array $member) => count($member) === 1));
            }
            if ($host instanceof \DateTimeImmutable && $result instanceof \DateTimeImmutable) {
                $copy = $this->interpreter->clone($object);
                $this->attach($copy, $result);
                return $copy;
            }
            return $isRaw ? $result : $this->fromHost($result);
        }), $isLenient);
    }

    /**
     * Calls a method of a number. The host reads the arguments itself, for it takes a number, a text or an integer in a way of its own.
     *
     * @param array<int|string, mixed> $args
     * @param array<int|string, mixed> $given the same for the host
     */
    private function callNumber(string $name, array $args, array $given, ?Obj $object, bool $isStrict): mixed
    {
        foreach ($args as $key => $value) {
            if ($value instanceof Obj && $value->host === null && $this->interpreter->classOf($value)->getMethod('__toString') !== null) {
                $given[$key] = new HostText($this->interpreter, $value);
            }
        }
        $host = $object->host ?? null;
        try {
            if ($host === null && $object !== null && $name === '__construct') {
                $this->attach($object, $isStrict ? new \BcMath\Number(...$given) : Weak::make(self::NUMBER, $given));
                return null;
            }
            if ($host === null && $object !== null && $name === '__unserialize') {
                $this->restore($object, self::NUMBER, $args[0] ?? $args['data'], true);
                return null;
            }
            $host ??= throw $this->interpreter->unsupported("Calling {$name}() of a number that was never given a value is not modelled");
            return $this->fromHost($isStrict ? $host->$name(...$given) : Weak::callMethod($host, $name, $given));
        } catch (\TypeError $error) {
            // It names the class of what it was given, which is that of the program.
            if (preg_match('/^.*?Argument #(\d+) .*, (.+) given$/s', $error->getMessage(), $match) === 1) {
                $place = $match[1] - 1;
                $value = $args[$place] ?? $args[(new \ReflectionMethod(self::NUMBER, $name))->getParameters()[$place]->name] ?? null;
                if ($value instanceof Obj) {
                    throw $this->interpreter->error('TypeError', substr($error->getMessage(), 0, -strlen(", {$match[2]} given")) . ', ' . Types::nameOf($value) . ' given');
                }
            }
            throw $error;
        }
    }

    /**
     * Calls a method of an address that tells the errors by reference.
     *
     * @param array<int|string, mixed> $args
     * @param array<int|string, mixed> $given the same for the host
     * @param int $place of the parameter for the errors
     */
    private function findErrors(string $class, string $name, array &$args, array $given, int $place, ?Obj $object, bool $isStrict): mixed
    {
        $key = array_key_exists($place, $args) ? $place : (new \ReflectionMethod($class, $name))->getParameters()[$place]->name;
        $isWanted = array_key_exists($key, $args);
        $errors = $none = new \stdClass();
        if ($isWanted) {
            $given[$key] = &$errors;
        }
        try {
            if ($name === '__construct' && $object?->host === null) {
                $this->attach($object, $isStrict ? new $class(...$given) : Weak::make($class, $given));
                return null;
            }
            $of = $object === null ? $class : $this->getHost($object);
            return $this->fromHost(match (true) {
                !$isStrict => Weak::callMethod($of, $name, $given),
                is_string($of) => $of::$name(...$given),
                default => $of->$name(...$given),
            });
        } finally {
            if ($isWanted && $errors !== $none) {
                $found = $this->fromHost($errors);
                $args[$key] = $this->interpreter->held?->convert($args, $key, $found, $isStrict) ?? $found;
            }
        }
    }

    /**
     * Does what may find that an object was never made ready, and says so with the class that the program knows.
     *
     * @param list<Obj> $objects those it may be
     */
    private function name(array $objects, bool $isOfBase, \Closure $do): mixed
    {
        try {
            return $do();
        } catch (\DateObjectError $error) {
            throw $isOfBase ? $error : $this->nameClass($error, ...$objects);
        }
    }

    /** @param array<int|string, mixed> $args */
    public function callFunction(string $name, array $args, bool $isStrict): mixed
    {
        $objects = array_values(array_filter($args, static fn (mixed $one) => $one instanceof Obj));
        foreach ($args as $key => $value) {
            if ($value instanceof Obj) {
                $args[$key] = $this->toHost($value);
            } elseif ($name === 'hash_init' && is_array($value)) {
                $args[$key] = array_map(fn (mixed $item) => $item instanceof Obj && $this->interpreter->classOf($item)->getMethod('__toString') !== null ? new HostText($this->interpreter, $item) : $this->toHost($item), $value);
            }
        }
        if ($name === 'mb_http_input' && isset($this->interpreter->request->encodings[$from = strtoupper((string) ($args[0] ?? ''))])) {
            return $this->interpreter->request->encodings[$from];
        }
        $do = fn () => $this->interpreter->limitMemory($args, static fn () => $isStrict ? $name(...$args) : Weak::call($name, $args));
        $result = $objects === [] ? $do() : $this->name($objects, false, $do);
        if ($name === 'date_default_timezone_set' && $result === true) {
            $this->interpreter->hasTimezone = true; // the setting date.timezone changes nothing any more
        }
        return is_object($result) ? $this->fromHost($result) : $result;
    }

    /** Whether an error of the host is one of its classes for dates, random numbers or addresses. */
    public static function names(\Throwable $error): bool
    {
        return preg_match('/^(Date|Random\\\\|Uri\\\\)/', $error::class) === 1;
    }

    /** Fills an object from what serialize() wrote of it. */
    private function restore(Obj $object, string $class, array $data, bool $isFinal): void
    {
        $engine = $class === 'Random\\Randomizer' && count($data) === 1 && is_array($data[0] ?? null) && count($data[0]) === 1 ? $data[0]['engine'] ?? null : null;
        if ($engine instanceof Obj && $object->host === null && $this->interpreter->isInstance($engine, 'Random\\Engine')) {
            $this->attach($object, new \Random\Randomizer($this->toHost($engine)));
            return;
        }
        if ($isFinal && $object->host === null) {
            $text = 'O:' . strlen($class) . ":\"{$class}\"" . substr(serialize($this->toHost($data)), 1);
            $host = unserialize($text, ['allowed_classes' => self::CLASSES]);
            $this->attach($object, is_object($host) ? $host : throw new \LogicException("The host cannot read {$class}"));
            return;
        }
        $host = $this->getHost($object);
        $own = $data;
        if (!$isFinal) {
            $names = match (true) {
                $host instanceof \DateTimeInterface => ['date', 'timezone_type', 'timezone'],
                $host instanceof \DateTimeZone => ['timezone_type', 'timezone'],
                $host instanceof \DateInterval => self::INTERVAL,
                default => ['start', 'current', 'end', 'interval', 'recurrences', 'include_start_date', 'include_end_date'],
            };
            // What was private in a class that is not there has no place.
            $own = array_filter(array_diff_key($data, array_flip($names)), fn (int|string $name) => is_string($name) && (preg_match('/^\0([^*\0][^\0]*)\0/', $name, $match) !== 1 || $this->interpreter->findClass($match[1]) !== null), ARRAY_FILTER_USE_KEY);
            $data = array_intersect_key($data, array_flip($names));
        }
        $host->__unserialize($this->toHost($data));
        if (!$isFinal && $own !== []) {
            $this->interpreter->need('stdClass'); // for the functions of the same file
            $this->interpreter->callValue('TlaPhp\\Php\\restore_properties', [$object, $own]);
        }
    }

    // Objects

    /** Whether an object is of such a class, or of one that extends it. */
    public static function findBase(?ClassDef $class): ?string
    {
        for (; $class !== null; $class = $class->parent) {
            if (self::isFile($class->file)) {
                return self::findClass($class->name);
            }
        }
        return null;
    }

    /** The object of the host that does the work, made without its constructor when that did not run. */
    public function getHost(Obj $object): ?object
    {
        if ($object->host === null && $this->interpreter->isCommandLine) {
            $base = self::findBase($this->interpreter->classOf($object));
            $class = $base === null ? null : new \ReflectionClass($base);
            if ($class !== null && (!$class->isFinal() || $class->getConstructor() === null)) {
                $this->attach($object, $class->getConstructor() === null ? new $base() : $class->newInstanceWithoutConstructor());
            }
        }
        return $object->host;
    }

    /** @var \WeakMap<Obj, array<string, mixed>> what a DatePeriod holds, for it to stay the same */
    private \WeakMap $parts;
    /** @var \WeakMap<Obj, Obj> the engine of each randomizer */
    private \WeakMap $engines;

    public function attach(Obj $object, object $host): void
    {
        $object->host = $host;
        $this->hasNumbers = $this->hasNumbers || $host instanceof \BcMath\Number;
        $this->holders[$host] = \WeakReference::create($object);
        if ($host instanceof \Random\Randomizer) {
            $this->engines[$object] = $this->fromHost($host->engine); // PHP has it as an object from the start
        }
    }

    /** A clone of what an object holds, for a clone of the object. */
    public function copy(Obj $object): object
    {
        return $this->reach($object, static fn (object $host) => clone $host);
    }

    public function toHost(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map($this->toHost(...), $value);
        }
        if (!$value instanceof Obj) {
            return $value;
        }
        $class = $this->interpreter->classOf($value);
        $host = $this->getHost($value);
        if ($host !== null) {
            return $host;
        }
        if ($class->isEnum()) {
            return $class->isStub && enum_exists($class->name, false) ? constant("{$class->name}::{$value->props['name']}") : new \stdClass();
        }
        if ($class->isA('Random\\Engine')) {
            $this->attach($value, $class->isA('Random\\CryptoSafeEngine') ? new class($this->interpreter, $value) extends HostEngine implements \Random\CryptoSafeEngine {} : new HostEngine($this->interpreter, $value));
            return $value->host;
        }
        return new \stdClass();
    }

    /** The object of the program for one of the host. A new one is of the class that was called, when that extends the one it has there. */
    public function fromHost(mixed $value, ?ClassDef $static = null): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item) => $this->fromHost($item), $value);
        }
        if (!is_object($value)) {
            return $value;
        }
        $known = ($this->holders[$value] ?? null)?->get();
        if ($known !== null) {
            return $known;
        }
        if ($value instanceof HostEngine) {
            return $value->object;
        }
        if ($value instanceof \Uri\WhatWg\UrlValidationError) {
            $object = $this->interpreter->allocate($this->interpreter->need($value::class));
            $object->props = ['context' => $value->context, 'type' => $this->fromHost($value->type), 'failure' => $value->failure];
            return $object;
        }
        if ($value instanceof \UnitEnum) {
            return $this->interpreter->classConstant($this->interpreter->need($value::class), $value->name);
        }
        $name = self::findClass($value::class) ?? throw $this->interpreter->unsupported('An object of ' . $value::class . ' is not modelled here');
        $object = $this->interpreter->allocate($static !== null && self::findBase($static) === $name ? $static : $this->interpreter->need($name));
        $this->attach($object, $value);
        return $object;
    }

    // Properties

    /** Whether the host has this property, so that it is read and written there. */
    public function owns(Obj $object, string $name): bool
    {
        $host = $this->getHost($object);
        return $host !== null && !$host instanceof HostEngine && ($host instanceof \DateInterval ? in_array($name, self::INTERVAL, true) : property_exists($host, $name));
    }

    public function read(Obj $object, string $name): mixed
    {
        return $this->reach($object, fn (object $host) => $this->fromHost($host->$name));
    }

    public function has(Obj $object, string $name): bool
    {
        return $this->reach($object, static fn (object $host) => isset($host->$name));
    }

    public function write(Obj $object, string $name, mixed $value): mixed
    {
        $this->reach($object, function (object $host) use ($name, $value): void {
            $host->$name = $this->toHost($value);
        });
        return $value;
    }

    public function remove(Obj $object, string $name): void
    {
        $this->reach($object, function (object $host) use ($object, $name): void {
            try {
                unset($host->$name);
            } catch (\Error $error) {
                throw $this->interpreter->error('Error', str_replace('Cannot unset ' . $host::class . '::', "Cannot unset {$object->class}::", $error->getMessage()));
            }
        });
    }

    /** What code finds that wants to write inside of a property, or to refer to it: PHP gives only a copy. */
    public function readToWrite(Obj $object, string $name): mixed
    {
        if ($object->host instanceof \DatePeriod) {
            throw $this->interpreter->error('Error', 'Cannot modify readonly property ' . $object->host::class . "::\${$name}");
        }
        return $this->read($object, $name);
    }

    /** Compares two objects, when the host has both. */
    public function compare(string $operator, Obj $left, Obj $right): bool|int|null
    {
        return $this->getHost($left) === null || $this->getHost($right) === null ? null : $this->reach($left, static fn (object $host) => Weak::operate($operator, $host, $right->host));
    }

    /** @return array<int|string, mixed> what the host shows of it: all, or only what get_object_vars() gives */
    public function show(Obj $object, bool $isAll = true): array
    {
        $host = $this->getHost($object);
        if ($host === null || $host instanceof HostEngine) {
            return [];
        }
        return $this->reach($object, function (object $host) use ($object, $isAll): array {
            $members = $isAll ? (array) $host : get_object_vars($host);
            if (!self::isShownFirst($object)) {
                return $this->fromHost($members);
            }
            return $this->parts[$object] = $this->fromHost($members); // its parts are the same objects each time
        });
    }

    /** @return \Generator<string, mixed> what a foreach over an object gives of the host: only an interval has its values as properties */
    public function walk(Obj $object): \Generator
    {
        for ($at = 0; $this->getHost($object) instanceof \DateInterval && $at < count($shown = $this->show($object, false)); $at++) {
            $name = (string) array_keys($shown)[$at];
            yield $name => $shown[$name];
        }
    }

    public static function isShownFirst(Obj $object): bool
    {
        return PHP_VERSION_ID < 80500 && $object->host instanceof \DatePeriod;
    }

    /**
     * What the program has in an object, with what the host has in it. Before PHP 8.5 a DatePeriod keeps its own first.
     *
     * @param array<int|string, mixed> $members
     * @param array<int|string, mixed> $shown
     * @return array<int|string, mixed>
     */
    public static function join(Obj $object, array $members, array $shown): array
    {
        return self::isShownFirst($object) ? $shown + $members : $members + $shown;
    }

    /** Lets the host work on an object, and throws for the program what it throws. */
    public function reach(Obj $object, \Closure $do): mixed
    {
        try {
            return $do($this->getHost($object));
        } catch (\Throwable $error) {
            throw $this->interpreter->translate($error);
        }
    }

    /** The host says which class of its own was not made ready, and not which one of the program. */
    private function nameClass(\DateObjectError $error, Obj ...$objects): \Throwable
    {
        foreach (preg_match('/^Object of type (\w+) has/', $error->getMessage(), $match) === 1 ? $objects : [] as $object) {
            if ($object->host !== null && $object->host::class === $match[1] && array_filter((array) $object->host, static fn (mixed $one) => is_object($one) || is_string($one)) === []) {
                return $this->interpreter->error($error::class, $object->class === $match[1] ? $error->getMessage() : str_replace("Object of type {$match[1]} has", "Object of type {$object->class} (inheriting {$match[1]}) has", $error->getMessage()));
            }
        }
        return $this->interpreter->translate($error);
    }

    /** @return \Generator<mixed, mixed> what a loop over it gives */
    public function iterate(Obj $object): \Generator
    {
        $handle = Handle::take(); // PHP makes an object for the loop
        $rounds = $this->reach($object, static function (\IteratorAggregate $host): \Iterator {
            $rounds = $host->getIterator();
            $rounds->rewind();
            return $rounds;
        });
        for ($this->keepParts($object); $rounds->valid(); $rounds->next(), $this->keepParts($object)) {
            yield $rounds->key() => $this->fromHost($rounds->current());
        }
    }

    private function keepParts(Obj $object): void
    {
        if (self::isShownFirst($object)) {
            $this->show($object);
        }
    }

    /** Does the operator with what operate() gave. PHP asks for strict types not where the operator is, but where its function was called. */
    public function compute(string $operator, mixed $left, mixed $right): mixed
    {
        if (is_string($left) && in_array($operator, ['+', '-', '*', '/', '%', '**'], true) && !is_numeric($left) && preg_match('/^\s*[+-]?(\d|\.\d)/', $left) === 1) {
            try {
                bcadd($left, '0');
            } catch (\ValueError) {
                // PHP goes on to read the text as a number of its own, and complains about that too, where no handler hears it.
                $this->interpreter->warn('A non-numeric value encountered');
                throw new \ValueError('Left string operand cannot be converted to BcMath\Number');
            }
        }
        return $this->interpreter->isCalledStrictly() ? Weak::apply($operator, $left, $right) : Weak::operate($operator, $left, $right);
    }

    /** The sides of an operator for the host when one is a number of BcMath, or null when none is. */
    public function operate(mixed $left, mixed $right): ?array
    {
        foreach ([$left, $right] as $value) {
            if ($value instanceof Obj && $value->host instanceof \BcMath\Number) {
                foreach ([$left, $right] as $other) {
                    if ($other instanceof Obj && !$other->host instanceof \BcMath\Number) {
                        return null;
                    }
                }
                return [$left instanceof Obj ? $left->host : $left, $right instanceof Obj ? $right->host : $right];
            }
        }
        return null;
    }
}
