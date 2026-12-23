<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\Objects;

use TlaPhp\Php\Run\HostObjects;
use TlaPhp\Php\Run\Interpreter;
use TlaPhp\Php\Run\Lambda;
use TlaPhp\Php\Run\Obj;
use TlaPhp\Php\Run\World\Copier;

/** Everything a call may change: the object, what it refers to, and static properties and variables. */
final readonly class Memory
{
    /** @param Obj $all a holder, so that what the object and the statics share stays shared in copies */
    private function __construct(private Obj $all)
    {
    }

    public static function take(Obj $object, Interpreter $interpreter): self
    {
        return new self(Copier::copy(new Obj('stdClass', ['object' => $object, 'statics' => $interpreter->getStatics()]), $interpreter));
    }

    /** Puts a copy of it back, and gives the object. */
    public function restore(Interpreter $interpreter): Obj
    {
        $interpreter->reset();
        $copy = Copier::copy($this->all, $interpreter);
        $interpreter->setStatics($copy->props['statics']);
        return $copy->props['object'];
    }

    /** Another copy of the object, beside one that was put back. */
    public function copy(Interpreter $interpreter): Obj
    {
        return Copier::copy($this->all, $interpreter)->props['object'];
    }

    /** @return array<string, array<string, mixed>> the static variables that are not at their first value, by function */
    public function getStaticVariables(): array
    {
        return $this->all->props['statics']['variables'];
    }

    public function getObject(): Obj
    {
        return $this->all->props['object'];
    }

    /**
     * The same text for memories that no code could tell apart.
     *
     * @param bool $withPositions whether where next() and end() left each array counts
     */
    public function getKey(Interpreter $interpreter, bool $withPositions = true, ?Symmetry $symmetry = null): string
    {
        // The counter of random tokens only says that the next one is new.
        $all = $this->all->props;
        unset($all['statics']['tokens']);
        // Its keys, those of the statics, the names of their owners, and their own names.
        return self::hash($all, $interpreter, $withPositions, $symmetry, 4);
    }

    /** As getKey(), for any value. */
    public static function hash(mixed $value, Interpreter $interpreter, bool $withPositions = true, ?Symmetry $symmetry = null, int $fixed = 0): string
    {
        $write = static function (?Renaming $names) use ($value, $interpreter, $withPositions, $fixed): string {
            $seen = new \SplObjectStorage();
            $references = [];
            return self::write($value, $seen, $references, $interpreter, $withPositions, $names, $fixed);
        };
        return hash('xxh128', $symmetry === null ? $write(null) : $symmetry->choose($write));
    }

    private static function showInfinite(float $value): string
    {
        return is_nan($value) ? 'NAN' : ($value > 0 ? 'INF' : '-INF');
    }

    /**
     * @param \SplObjectStorage<Obj, int> $seen
     * @param array<string, int> $references those met, by their identifiers
     * @param Renaming|null $names other names for cases of enums and their values; see Symmetry
     * @param int $fixed how many levels of arrays have keys that are part of the code, such as names of properties
     */
    private static function write(mixed $value, \SplObjectStorage $seen, array &$references, Interpreter $interpreter, bool $withPositions, ?Renaming $names = null, int $fixed = 0): string
    {
        $renamed = $names !== null && is_array($value) && $value !== [] && $fixed === 0 && !$interpreter->madeReferences ? self::renameKeys($value, $names) : [];
        if ($names !== null && $renamed !== []) {
            // By case: the order of such an array does not count.
            ksort($renamed, SORT_STRING);
            $text = '{';
            foreach ($renamed as $name => $key) {
                $text .= strlen((string) $name) . ":{$name}=>" . self::write($value[$key], $seen, $references, $interpreter, $withPositions, $names) . ',';
            }
            return "{$text}}";
        }
        if (is_array($value)) {
            $at = key($value);
            $text = $withPositions && $at !== array_key_first($value) ? '@' . serialize($at) . '[' : '[';
            foreach ($value as $key => $item) {
                $label = is_int($key) ? $key : strlen($key) . ":{$key}";
                $renamed = $fixed === 0 && is_string($key) ? $names?->renameText($key) : null;
                if ($renamed !== null) {
                    $label = "={$renamed}";
                }
                $id = $interpreter->madeReferences ? \ReflectionReference::fromArrayElement($value, $key)?->getId() : null;
                if ($id !== null && isset($references[$id])) {
                    $text .= $label . "=>&{$references[$id]},";
                    continue;
                }
                if ($id !== null) {
                    $references[$id] = count($references);
                }
                $text .= $label . '=>' . self::write($item, $seen, $references, $interpreter, $withPositions, $names, max(0, $fixed - 1)) . ',';
            }
            return "{$text}]";
        }
        if (!$value instanceof Obj) {
            return serialize((is_string($value) ? $names?->renameText($value) : null) ?? $value);
        }
        if (isset($seen[$value])) {
            return "#{$seen[$value]}";
        }
        $class = $interpreter->classOf($value);
        if ($class->isEnum()) {
            $name = "{$value->class}::{$value->props['name']}";
            return $names?->renameCase($name) ?? $name;
        }
        $seen[$value] = count($seen);
        if (HostObjects::isNumber($value)) {
            return "{$value->class}(" . HostObjects::writeNumber($value) . ')';
        }
        $text = $value->class;
        if ($value instanceof Lambda) {
            $text .= "{$value->function->file}:{$value->function->name}:" . ($value->native ?? $value->function->node->getStartFilePos()) . self::write($value->bound, $seen, $references, $interpreter, $withPositions, $names)
                . ($value->object === null ? '' : self::write($value->object, $seen, $references, $interpreter, $withPositions, $names));
        }
        return $text . self::write($value->props, $seen, $references, $interpreter, $withPositions, $names, $value->class === 'stdClass' ? 0 : 1);
    }

    /**
     * The keys of an array by their new names, when each is a case.
     *
     * @param array<mixed> $array
     * @return array<string, string>
     */
    private static function renameKeys(array $array, Renaming $names): array
    {
        $renamed = [];
        foreach ($array as $key => $_) {
            $name = is_string($key) ? $names->renameText($key) : null;
            if ($name === null) {
                return [];
            }
            $renamed[$name] = $key;
        }
        return $renamed;
    }

    /** A value as PHP code would make it, for people. */
    public static function show(mixed $value, Interpreter $interpreter, int $depth = 0): string
    {
        if (is_array($value)) {
            if ($depth > 3) {
                return '[...]';
            }
            $items = [];
            foreach ($value as $key => $item) {
                $items[] = (array_is_list($value) ? '' : (is_int($key) ? $key : "'{$key}'") . ' => ') . self::show($item, $interpreter, $depth + 1);
            }
            return '[' . implode(', ', $items) . ']';
        }
        if (is_string($value)) {
            return "'" . (strlen($value) > 80 ? substr($value, 0, 77) . '...' : $value) . "'";
        }
        if (!$value instanceof Obj) {
            return match (true) {
                $value === null => 'null',
                is_bool($value) => $value ? 'true' : 'false',
                is_float($value) => is_finite($value) ? (string) json_encode($value, JSON_PRESERVE_ZERO_FRACTION) : self::showInfinite($value),
                default => (string) $value,
            };
        }
        if ($value instanceof Lambda) {
            return 'a closure';
        }
        $class = $interpreter->classOf($value);
        if ($class->isEnum()) {
            return "{$class->shortName}::{$value->props['name']}";
        }
        if (HostObjects::isNumber($value)) {
            return "{$class->shortName}('" . HostObjects::writeNumber($value) . "')";
        }
        $items = [];
        foreach ($depth > 3 ? [] : $value->props as $name => $item) {
            $items[] = "{$name}: " . self::show($item, $interpreter, $depth + 1);
        }
        return "{$class->shortName}(" . ($depth > 3 && $value->props !== [] ? '...' : implode(', ', $items)) . ')';
    }

    /** A value for JSON. */
    public static function toJson(mixed $value, Interpreter $interpreter, int $depth = 0): mixed
    {
        if (is_array($value)) {
            return $depth > 6 ? '...' : array_map(fn (mixed $item) => self::toJson($item, $interpreter, $depth + 1), $value);
        }
        if (!$value instanceof Obj) {
            // JSON has neither all strings nor all numbers of PHP.
            return is_string($value) && preg_match('//u', $value) !== 1 ? base64_encode($value) : (is_float($value) && !is_finite($value) ? self::showInfinite($value) : $value);
        }
        if ($value instanceof Lambda || $interpreter->classOf($value)->isEnum() || $depth > 6 || HostObjects::isNumber($value)) {
            return self::show($value, $interpreter);
        }
        return ['class' => $value->class] + array_map(fn (mixed $item) => self::toJson($item, $interpreter, $depth + 1), $value->props);
    }
}
