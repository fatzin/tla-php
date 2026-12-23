<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/**
 * The references that properties with a type hold. Whatever is written through one of them must suit all of its
 * properties, which are found again by the identity of the reference.
 */
final class TypedReferences
{
    /** @var array<string, list<array{\WeakReference<Obj>|string, PropertyDef, string}>> the properties of each: the object or the class, the declaration and the key */
    public array $holders = [];
    private int $most = 256;

    public function __construct(private readonly Interpreter $interpreter, private readonly Types $types)
    {
    }

    /** Notes that a property, which is a reference now, limits what may be written through it. */
    public function add(Obj|string $owner, PropertyDef $def, string $key): void
    {
        $id = $this->identify($owner, $key);
        if ($id === null || $def->type === null) {
            return;
        }
        $holders = $this->list($id);
        foreach ($holders as [$other, , $its]) {
            if ($its === $key && ($other instanceof \WeakReference ? $other->get() : $other) === $owner) {
                return;
            }
        }
        $this->holders[$id] = [...$holders, [$owner instanceof Obj ? \WeakReference::create($owner) : $owner, $def, $key]];
        if (count($this->holders) > $this->most) {
            foreach (array_keys($this->holders) as $one) {
                $this->list($one);
            }
            $this->most = 2 * count($this->holders) + 256;
        }
    }

    private function identify(Obj|string $owner, string $key): ?string
    {
        $items = $owner instanceof Obj ? $owner->props : $this->interpreter->getStaticsOf($owner);
        return array_key_exists($key, $items) ? \ReflectionReference::fromArrayElement($items, $key)?->getId() : null;
    }

    /** @return list<array{\WeakReference<Obj>|string, PropertyDef, string}> those that still hold it: a later reference may get the same identity */
    private function list(string $id): array
    {
        $left = [];
        foreach ($this->holders[$id] ?? [] as $holder) {
            $owner = $holder[0] instanceof \WeakReference ? $holder[0]->get() : $holder[0];
            if ($owner !== null && $this->identify($owner, $holder[2]) === $id) {
                $left[] = $holder;
            }
        }
        if ($left === []) {
            unset($this->holders[$id]);
        } else {
            $this->holders[$id] = $left;
        }
        return $left;
    }

    /**
     * The properties that hold an element of an array, when it is a reference.
     *
     * @param array<int|string, mixed> $items
     * @return list<PropertyDef>
     */
    public function find(array $items, int|string $key): array
    {
        $key = array_key_first([$key => 0]); // '1' is 1 there
        $id = array_key_exists($key, $items) ? \ReflectionReference::fromArrayElement($items, $key)?->getId() : null;
        return $id === null || !isset($this->holders[$id]) ? [] : array_column($this->list($id), 1);
    }

    /**
     * What a value becomes when it is written to an element of an array.
     *
     * @param array<int|string, mixed> $items
     */
    public function convert(array $items, int|string $key, mixed $value, bool $isStrict): mixed
    {
        $first = null;
        $result = $value;
        $isConverted = false;
        foreach ($this->find($items, $key) as $def) {
            [$fits, $converted] = $this->types->convert($def->type, $value, $isStrict, $def->class, $def->class);
            if (!$fits) {
                throw $this->interpreter->error('TypeError', 'Cannot assign ' . Types::nameOf($value) . " to reference held by {$this->describe($def)}");
            }
            $isOther = is_scalar($value) && $converted !== $value && $value === $value;
            if ($first === null) {
                [$first, $result, $isConverted] = [$def, $converted, $isOther];
            } elseif ($isOther !== $isConverted ? $isOther || $converted !== $result : $isOther && $converted !== $result) {
                throw $this->interpreter->error('TypeError', 'Cannot assign ' . Types::nameOf($value) . " to reference held by {$this->describe($first)} and {$this->describe($def)}, as this would result in an inconsistent type conversion");
            }
        }
        return $result;
    }

    public function describe(PropertyDef $def): string
    {
        return "property {$def->class->name}::\${$def->name} of type " . Types::writeOf($def);
    }

    /**
     * The property that cannot hold what an integer becomes past the last one, if any.
     *
     * @param array<int|string, mixed> $items
     */
    public function findLimit(array $items, int|string $key): ?PropertyDef
    {
        foreach ($this->find($items, $key) as $def) {
            if (!$this->types->convert($def->type, 1.5, true, $def->class, $def->class)[0]) {
                return $def;
            }
        }
        return null;
    }

    /**
     * The property that cannot hold an array, which PHP would make of nothing.
     *
     * @param array<int|string, mixed> $items
     */
    public function findArrayLimit(array $items, int|string $key): ?PropertyDef
    {
        foreach ($this->find($items, $key) as $def) {
            if (!$this->types->convert($def->type, [], true, $def->class, $def->class)[0]) {
                return $def;
            }
        }
        return null;
    }
}
