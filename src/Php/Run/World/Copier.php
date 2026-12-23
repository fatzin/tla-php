<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

use TlaPhp\Php\Run\GeneratorObj;
use TlaPhp\Php\Run\Interpreter;
use TlaPhp\Php\Run\Lambda;
use TlaPhp\Php\Run\Obj;

/** Copies objects with everything they refer to, keeping what is shared shared. */
final class Copier
{
    /** @var \SplObjectStorage<Obj, Obj> */
    private \SplObjectStorage $copies;

    /** @var array<string, array{mixed}> the value of each reference, by the identifier of the original */
    private array $references = [];
    /** @var array<string, int> how many properties and elements share each reference */
    private array $shares = [];
    /** @var list<array{Obj, string, string}> properties that are references: the copy, the name and the identifier */
    private array $bound = [];

    private function __construct(private readonly Interpreter $interpreter)
    {
        $this->copies = new \SplObjectStorage();
    }

    public static function copy(Obj $object, Interpreter $interpreter): Obj
    {
        $copier = new self($interpreter);
        $copy = $copier->copyObject($object);
        foreach ($copier->bound as [$holder, $name, $id]) {
            if ($copier->shares[$id] > 1) {
                $interpreter->watchReference($holder, $name);
            }
        }
        return $copy;
    }

    public static function copyValue(mixed $value, Interpreter $interpreter): mixed
    {
        if (is_array($value)) {
            return self::copy(new Obj('stdClass', ['value' => $value]), $interpreter)->props['value'];
        }
        return $value instanceof Obj ? self::copy($value, $interpreter) : $value;
    }

    /**
     * What serialize() and unserialize() would give back, with the methods that they call.
     *
     * @return array{mixed}|null null for what cannot be serialized: a closure, a generator, something of reflection
     */
    public static function store(mixed $value, Interpreter $interpreter): ?array
    {
        $copier = new self($interpreter);
        return $copier->storeValue($value) ? [$value] : null;
    }

    /** Replaces a value by what is stored of it, and says whether it could be. */
    private function storeValue(mixed &$value): bool
    {
        if (is_array($value)) {
            $stored = [];
            foreach ($value as $key => $item) {
                if (!$this->storeValue($item)) {
                    return false;
                }
                $stored[$key] = $item;
            }
            $value = $stored;
            return true;
        }
        if (!$value instanceof Obj) {
            return true;
        }
        if (isset($this->copies[$value])) {
            $value = $this->copies[$value];
            return true;
        }
        if ($value->lazy !== null || $value instanceof Lambda || $value instanceof GeneratorObj || $value->class === 'WeakMap' || str_starts_with($value->class, 'Reflection')) {
            return false;
        }
        $class = $this->interpreter->classOf($value);
        if ($class->isEnum()) {
            return true;
        }
        $object = $value;
        $copy = clone $object;
        $this->copies[$object] = $value = $copy;
        if ($class->getMethod('__serialize') !== null) {
            $data = $this->interpreter->callMethod($object, '__serialize');
            if (!$this->storeValue($data)) {
                return false;
            }
            $copy->props = $this->interpreter->getDefaults($class);
            if ($class->getMethod('__unserialize') !== null) {
                $this->interpreter->callMethod($copy, '__unserialize', [$data]);
            } else {
                $copy->props = $data + $copy->props;
            }
            return true;
        }
        $props = $object->props;
        if ($class->getMethod('__sleep') !== null) {
            $props = [];
            foreach ($this->interpreter->callMethod($object, '__sleep') as $name) {
                foreach ([$name, "\0{$class->name}\0{$name}", preg_replace('/^\0[^\0]+\0/', '', $name)] as $key) {
                    if (array_key_exists($key, $object->props)) {
                        $props[$key] = $object->props[$key];
                        break;
                    }
                }
            }
        }
        if (!$this->storeValue($props)) {
            return false;
        }
        $copy->props = $props + $this->interpreter->getDefaults($class);
        if ($class->getMethod('__wakeup') !== null) {
            $this->interpreter->callMethod($copy, '__wakeup');
        }
        return true;
    }

    private function copyObject(Obj $object): Obj
    {
        if (isset($this->copies[$object])) {
            return $this->copies[$object];
        }
        if ($object instanceof GeneratorObj) {
            throw $this->interpreter->unsupported('A generator cannot be kept in a property here');
        }
        if ($this->interpreter->classOf($object)->isEnum()) {
            return $object;
        }
        $copy = clone $object;
        $this->copies[$object] = $copy;
        $copy->props = $this->copyArray($object->props, $copy);
        if ($object instanceof Lambda && $copy instanceof Lambda) {
            $copy->bound = $this->copyArray($object->bound);
            $copy->object = $object->object === null ? null : $this->copyObject($object->object);
        }
        return $copy;
    }

    /**
     * Whether it holds nothing that could be shared, so that PHP copies it when it changes.
     *
     * @param array<int|string, mixed> $items
     */
    private function isPlain(array $items): bool
    {
        foreach ($items as $key => $item) {
            if (is_array($item) || $item instanceof Obj || ($this->interpreter->madeReferences && \ReflectionReference::fromArrayElement($items, $key) !== null)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<int|string, mixed> $items
     * @param Obj|null $holder the copy whose properties they are
     * @return array<int|string, mixed>
     */
    private function copyArray(array $items, ?Obj $holder = null): array
    {
        if ($this->isPlain($items)) {
            return $items;
        }
        $copy = [];
        foreach ($items as $key => $item) {
            // One whose other places are gone is none any more.
            $id = $this->interpreter->madeReferences ? \ReflectionReference::fromArrayElement($items, $key)?->getId() : null;
            if ($id !== null) {
                $this->shares[$id] = ($this->shares[$id] ?? 0) + 1;
                $this->references[$id] ??= [$item instanceof Obj ? $this->copyObject($item) : (is_array($item) ? $this->copyArray($item) : $item)];
                $copy[$key] = &$this->references[$id][0];
                if ($holder !== null) {
                    $this->bound[] = [$holder, (string) $key, $id];
                }
                continue;
            }
            $copy[$key] = $item instanceof Obj ? $this->copyObject($item) : (is_array($item) ? $this->copyArray($item) : $item);
        }
        // Where next() and end() left it.
        $at = key($items);
        if ($at !== array_key_first($items)) {
            end($copy);
            if ($at === null) {
                next($copy);
            }
            while (key($copy) !== $at) {
                prev($copy);
            }
        }
        return $copy;
    }
}
