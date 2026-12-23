<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/**
 * What the caches of a system hold, between two runs of the command: in production they are full when a request comes,
 * and filling them takes most of the time of the first one. A file has the values of one state of the code.
 */
final class KeptValues
{
    /** @var array<string, string> */
    private array $texts = [];
    private bool $hasNew = false;

    private function __construct(private readonly Interpreter $interpreter, private readonly string $name)
    {
        $read = Shelf::readText($name);
        $texts = $read === null ? null : @unserialize($read, ['allowed_classes' => false]);
        $this->texts = is_array($texts) ? $texts : [];
    }

    public static function open(Interpreter $interpreter): self
    {
        return new self($interpreter, 'kept-' . SymfonyContainer::getFingerprint($interpreter));
    }

    /** @return array{mixed}|null */
    public function find(string $key): ?array
    {
        if (!isset($this->texts[$key])) {
            return null;
        }
        $objects = [];
        return [$this->decode(unserialize($this->texts[$key], ['allowed_classes' => false]), $objects)];
    }

    public function add(string $key, mixed $value): void
    {
        $seen = [];
        $this->texts[$key] = serialize($this->encode($value, $seen));
        $this->hasNew = true;
    }

    public function save(): void
    {
        if ($this->hasNew) {
            Shelf::writeText($this->name, serialize($this->texts));
            $this->hasNew = false;
        }
    }

    /**
     * Objects become arrays with a number, so that one that is in two places still is after it was read.
     *
     * @param array<int, array{int, Obj}> $seen
     */
    private function encode(mixed $value, array &$seen): mixed
    {
        if (is_array($value)) {
            $items = [];
            foreach ($value as $key => $item) {
                $items[$key] = is_array($item) || $item instanceof Obj ? $this->encode($item, $seen) : $item;
            }
            return ['a', $items];
        }
        if (!$value instanceof Obj) {
            return $value;
        }
        $id = spl_object_id($value);
        if (isset($seen[$id])) {
            return ['s', $seen[$id][0]];
        }
        if ($this->interpreter->classOf($value)->isEnum()) {
            return ['e', $value->class, $value->props['name']];
        }
        $seen[$id] = [count($seen), $value];
        if (HostObjects::isNumber($value)) {
            return ['n', HostObjects::writeNumber($value)];
        }
        return ['o', $value->class, $value->gone, $this->encode($value->props, $seen)[1]];
    }

    /** @param list<Obj> $objects */
    private function decode(mixed $value, array &$objects): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        switch ($value[0]) {
            case 's':
                return $objects[$value[1]];
            case 'e':
                return $this->interpreter->case($this->interpreter->need($value[1]), $value[2]);
            case 'n':
                return $objects[] = HostObjects::readNumber($value[1], $this->interpreter);
            case 'o':
                $objects[] = $object = new Obj($value[1]);
                $object->gone = $value[2];
                $object->props = $this->decode(['a', $value[3]], $objects);
                return $object;
        }
        $items = [];
        foreach ($value[1] as $key => $item) {
            $items[$key] = is_array($item) ? $this->decode($item, $objects) : $item;
        }
        return $items;
    }
}
