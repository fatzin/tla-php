<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/**
 * The properties of an object as one array, as an ArrayObject over it sees them: by the names that (array) gives, without
 * visibility, types or hooks.
 */
final class Table
{
    public function __construct(private readonly Interpreter $interpreter)
    {
    }

    /** @param list<mixed> $args */
    public function call(string $what, Obj $object, array $args): mixed
    {
        $object = $this->interpreter->realize($object);
        switch ($what) {
            case 'read':
                $table = [];
                foreach ($this->list($object) as $label => $key) {
                    if (\ReflectionReference::fromArrayElement($object->props, $key) !== null) {
                        $table[$label] = &$object->props[$key];
                    } else {
                        $table[$label] = $object->props[$key];
                    }
                }
                return $table;
            case 'write':
                $place = &$this->place($object, $args[0]);
                $place = $args[1];
                return null;
            case 'remove':
                $key = $this->list($object)[$args[0]] ?? null;
                if ($key !== null) {
                    unset($object->props[$key]);
                    if (isset($this->interpreter->classOf($object)->slots[$key])) {
                        $object->gone[$key] = true;
                    }
                }
                return null;
            case 'reorder':
                $keys = $this->list($object);
                $object->order = [];
                foreach ($args[0] as $label => $_) {
                    if (isset($keys[$label])) {
                        $object->order[$keys[$label]] = true;
                    }
                }
                return null;
        }
        throw new \LogicException($what);
    }

    /** The place of one of them, made when it is not there yet. */
    public function &place(Obj $object, int|string|null $label, bool $isReferred = false): mixed
    {
        $object = $this->interpreter->realize($object);
        if ($label === null) {
            $numbers = array_filter(array_keys($this->list($object)), is_int(...));
            $label = $numbers === [] ? 0 : max($numbers) + 1;
        }
        $key = $this->list($object, true)[$label] ?? $label;
        unset($object->gone[$key]);
        $def = $this->interpreter->classOf($object)->slots[$key] ?? null;
        if ($def?->isReadonly === true && $isReferred) {
            throw $this->interpreter->error('Error', "Cannot acquire reference to readonly property {$def->class->name}::\${$def->name}");
        }
        return $object->props[$key];
    }

    /** @return array<int|string, int|string> the keys that they have in the object, by these names */
    private function list(Obj $object, bool $withEmpty = false): array
    {
        $keys = [];
        foreach ($this->interpreter->listSlots($object) as $key => $def) {
            if (($def?->class->isStub === true && !$this->interpreter->isErrorOfPhp($def->class)) || (!$withEmpty && !array_key_exists($key, $object->props))) {
                continue;
            }
            $label = match ($def?->visibility) {
                null => Interpreter::plainKey($key),
                'private' => "\0{$def->class->name}\0{$def->name}",
                'protected' => "\0*\0{$def->name}",
                default => $def->name,
            };
            $keys[$label] = $key;
        }
        return $keys;
    }
}
