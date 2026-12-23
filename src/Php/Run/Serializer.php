<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** serialize() for the objects of the interpreted program, in PHP's own format. Unserializer reads it. */
final class Serializer
{
    /** @var \SplObjectStorage<Obj, int> the number of each object that was written */
    private \SplObjectStorage $written;
    /** @var array<string, int> the number of each reference that was written, by its identifier */
    private array $references = [];
    private int $count = 0;

    private function __construct(private readonly Interpreter $interpreter)
    {
        $this->written = new \SplObjectStorage();
    }

    public static function serialize(mixed $value, Interpreter $interpreter): string
    {
        return ($interpreter->natives->writer ?? new self($interpreter))->write($value);
    }

    /**
     * @param list<mixed> $values
     * @return list<string> the text of each, with numbers that go on from one to the next
     */
    public static function serializeAll(array $values, Interpreter $interpreter): array
    {
        $writer = $interpreter->natives->writer ?? new self($interpreter);
        return array_map(static fn (mixed $value) => $writer->write($value), $values);
    }

    private function write(mixed $value, bool $isReference = false): string
    {
        if (is_array($value)) {
            $this->count++;
            return 'a:' . $this->writeItems($value);
        }
        if (!$value instanceof Obj) {
            $this->count++;
            return is_resource($value) ? 'i:0;' : serialize($value);
        }
        if (isset($this->written[$value])) {
            $this->count += $isReference && $this->written[$value] !== 0 ? 0 : 1;
            return $this->written[$value] === 0 ? 'N;' : ($isReference ? 'R' : 'r') . ":{$this->written[$value]};";
        }
        $this->written[$value] = ++$this->count;
        $staysLazy = $value->lazy !== null && $value->staysLazy;
        if ($staysLazy && !$this->interpreter->isCommandLine) {
            throw $this->interpreter->unsupported("serialize() of a lazy {$value->class} with SKIP_INITIALIZATION_ON_SERIALIZE is not modelled");
        }
        if (!$staysLazy && $this->interpreter->classOf($value)->getMethod('__serialize') === null) {
            $this->interpreter->wake($value);
        }
        $class = $this->interpreter->classOf($value);
        if ($class->isEnum()) {
            $name = "{$class->name}:{$value->props['name']}";
            return 'E:' . strlen($name) . ":\"{$name}\";";
        }
        if ($value instanceof Lambda || $value instanceof GeneratorObj || self::isForbidden($class)) {
            throw $this->interpreter->error('Exception', "Serialization of '" . ($value instanceof Lambda ? 'Closure' : $class->name) . "' is not allowed");
        }
        $this->interpreter->hosts?->getHost($value);
        if ($value->host !== null && !$value->host instanceof HostEngine && $class->getMethod('__serialize') === null) {
            $this->interpreter->hosts?->reach($value, serialize(...)); // it says why not
        }
        $head = 'O:' . strlen($class->name) . ":\"{$class->name}\":";
        if ($class->getMethod('__serialize') !== null) {
            $data = $this->call($value, '__serialize');
            if (!is_array($data)) {
                throw $this->interpreter->error('TypeError', "{$class->name}::__serialize() must return an array");
            }
            return $head . $this->writeItems($data);
        }
        if ($class->isA('Serializable')) {
            $text = $this->call($value, 'serialize', true);
            if ($text === null) {
                $this->written[$value] = 0;
                return 'N;';
            }
            if (!is_string($text)) {
                throw $this->interpreter->error('Exception', "{$class->name}::serialize() must return a string or NULL");
            }
            return 'C:' . strlen($class->name) . ":\"{$class->name}\":" . strlen($text) . ":{{$text}}";
        }
        $chosen = $class->getMethod('__sleep') === null ? null : $this->call($value, '__sleep');
        if ($class->getMethod('__sleep') !== null && !is_array($chosen)) {
            $this->interpreter->warn("serialize(): {$class->name}::__sleep() should return an array only containing the names of instance-variables to serialize");
            return 'N;';
        }
        $members = [];
        foreach ($this->interpreter->listMembers($staysLazy && $value->lazy !== null ? $value : $this->interpreter->realize($value)) as $label => $member) {
            if (count($member) === 1) {
                $members[$label] = &$member[0];
            } elseif ($chosen !== null) {
                $empty[$label] = true;
            }
            unset($member);
        }
        if ($class->name === '__PHP_Incomplete_Class' && isset($members['__PHP_Incomplete_Class_Name'])) {
            $name = $members['__PHP_Incomplete_Class_Name'];
            unset($members['__PHP_Incomplete_Class_Name']);
            $head = 'O:' . strlen($name) . ":\"{$name}\":";
        }
        return $head . $this->writeItems($chosen === null ? $members : $this->choose($class, $chosen, $members, $empty ?? []), true);
    }

    /**
     * The members that __sleep() names.
     *
     * @param array<int|string, mixed> $names
     * @param array<int|string, mixed> $members
     * @param array<int|string, true> $empty those with a type and no value
     * @return array<int|string, mixed>
     */
    private function choose(ClassDef $class, array $names, array $members, array $empty): array
    {
        $chosen = [];
        foreach ($names as $name) {
            if (!is_string($name)) {
                $this->interpreter->warn("serialize(): {$class->name}::__sleep() should return an array only containing the names of instance-variables to serialize");
                $name = $this->interpreter->toString($name);
            }
            foreach ([$name, "\0{$class->name}\0{$name}", "\0*\0{$name}"] as $label) {
                if (array_key_exists($label, $chosen)) {
                    $this->interpreter->warn("serialize(): \"{$name}\" is returned from __sleep() multiple times");
                    continue 2;
                }
                if (array_key_exists($label, $members)) {
                    $chosen[$label] = &$members[$label];
                    continue 2;
                }
                if (isset($empty[$label])) {
                    continue 2;
                }
            }
            $this->interpreter->warn("serialize(): \"{$name}\" returned as member variable from __sleep() but does not exist");
        }
        return $chosen;
    }

    /** @param array<int|string, mixed> $items */
    private function writeItems(array $items, bool $areMembers = false): string
    {
        $text = count($items) . ':{';
        foreach ($items as $key => $item) {
            $text .= serialize($areMembers ? (string) $key : $key);
            $id = $this->interpreter->madeReferences ? \ReflectionReference::fromArrayElement($items, $key)?->getId() : null;
            if ($item instanceof Obj) {
                $text .= $this->write($item, $id !== null);
                continue;
            }
            if ($id !== null && isset($this->references[$id])) {
                $text .= "R:{$this->references[$id]};";
                continue;
            }
            if ($id !== null) {
                $this->references[$id] = $this->count + 1;
            }
            $text .= $this->write($item);
        }
        return $text . '}';
    }

    /** Whether PHP never writes or reads objects of a class. */
    public static function isForbidden(ClassDef $class): bool
    {
        if (Program::isAnonymous($class->name) || ($class->name === 'Directory' && PHP_VERSION_ID >= 80500)) {
            return true;
        }
        for ($at = $class; $at !== null; $at = $at->parent) {
            if (preg_match('/^(Closure|Generator|Fiber|WeakMap|WeakReference|Reflection(?!Exception|Named|Enum$)\w*|ReflectionNamedType|ReflectionEnum|SensitiveParameterValue|SplFileInfo|DirectoryIterator|FilesystemIterator|GlobIterator|RecursiveDirectoryIterator|SplFileObject|SplTempFileObject|SimpleXMLElement|InternalIterator|XMLReader|XMLWriter|PDO|PDOStatement|PDORow|Random\\\\Engine\\\\Secure)$/', $at->name) === 1) {
                return true;
            }
        }
        return false;
    }

    /** Calls the program, whose own calls of serialize() begin anew, unless it is a method of Serializable. */
    private function call(Obj $object, string $method, bool $isShared = false): mixed
    {
        $natives = $this->interpreter->natives;
        [$saved, $natives->writer] = [$natives->writer, $isShared ? $this : null];
        try {
            return $this->interpreter->callMethod($object, $method);
        } finally {
            $natives->writer = $saved;
        }
    }
}
