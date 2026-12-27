<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** Functions for arrays that have to look inside objects, or at the variables of the program. */
final class Arrays
{
    public function __construct(private readonly Interpreter $interpreter)
    {
    }

    /**
     * extract(), by the names of its flags in the source of PHP.
     *
     * @param array<int, mixed> $args
     */
    public function extract(array &$args, Scope $scope): int
    {
        $type = ($args[1] ?? EXTR_OVERWRITE) & 0xff;
        $isReference = (($args[1] ?? 0) & EXTR_REFS) !== 0;
        if ($type > EXTR_IF_EXISTS) {
            throw $this->interpreter->error('ValueError', 'extract(): Argument #2 ($flags) must be a valid extract type');
        }
        if (in_array($type, [EXTR_PREFIX_SAME, EXTR_PREFIX_ALL, EXTR_PREFIX_INVALID, EXTR_PREFIX_IF_EXISTS], true) && !isset($args[2])) {
            throw $this->interpreter->error('ValueError', 'extract(): Argument #3 ($prefix) is required when using this extract type');
        }
        $prefix = $args[2] ?? '';
        if ($prefix !== '' && !self::isName($prefix)) {
            throw $this->interpreter->error('ValueError', 'extract(): Argument #3 ($prefix) must be a valid identifier');
        }
        $count = 0;
        $values = $isReference ? [] : $args[0]; // the array may be in a variable that is written here
        foreach (array_keys($args[0]) as $key) {
            $isThere = is_string($key) && array_key_exists($key, $scope->vars);
            $name = $this->nameVariable($key, $type, $prefix, $isThere);
            if ($name === 'GLOBALS' && $scope === $this->interpreter->globals) {
                $count += $type === EXTR_OVERWRITE ? 1 : 0; // PHP counts it, and the variable cannot be seen
                continue;
            }
            if ($name === null) {
                continue;
            }
            if ($name === 'this') {
                if ($type === EXTR_SKIP) {
                    continue;
                }
                throw $this->interpreter->error('Error', 'Cannot re-assign $this');
            }
            if ($isReference) {
                $this->interpreter->madeReferences = true;
                $scope->vars[$name] = &$args[0][$key];
            } else {
                unset($value);
                $value = $values[$key];
                $scope->vars[$name] = $this->interpreter->fitReference($scope->vars, $name, $value);
            }
            $count++;
        }
        return $count;
    }

    private function nameVariable(int|string $key, int $type, string $prefix, bool $isThere): ?string
    {
        if (is_int($key) && $type !== EXTR_PREFIX_ALL && $type !== EXTR_PREFIX_INVALID) {
            return null;
        }
        $isPrefixed = match ($type) {
            EXTR_PREFIX_SAME => $key !== '' && ($isThere || $key === 'this'),
            EXTR_PREFIX_ALL => $key !== '',
            EXTR_PREFIX_INVALID => is_int($key) || !self::isName($key) || $key === 'this',
            EXTR_PREFIX_IF_EXISTS => $isThere,
            default => false,
        };
        if (($type === EXTR_SKIP && $isThere) || (in_array($type, [EXTR_IF_EXISTS, EXTR_PREFIX_IF_EXISTS], true) && !$isThere)) {
            return null;
        }
        if ($key === '' && $type === EXTR_PREFIX_ALL) {
            return null;
        }
        $name = $isPrefixed ? "{$prefix}_{$key}" : (string) $key;
        return self::isName($name) ? $name : null;
    }

    private static function isName(string $name): bool
    {
        return preg_match('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/D', $name) === 1;
    }

    /**
     * array_walk() and array_walk_recursive(). As the source of PHP does, it goes on with what the function made of the array.
     *
     * @param list<mixed> $more
     */
    public function walk(mixed &$target, Lambda $callback, array $more, bool $isDeep): void
    {
        if ($target instanceof Obj) {
            $this->walkObject($target, $callback, $more, $isDeep);
            return;
        }
        $isObject = false;
        foreach ($target as $key => &$item) {
            if ($isDeep && is_array($item)) {
                $this->enter($item, $callback, $more);
            } else {
                $values = [];
                $values[] = &$item;
                $values[] = $key;
                $this->interpreter->callLambda($callback, [...$values, ...$more], true);
            }
            if (!is_array($target)) {
                $isObject = true;
                break;
            }
        }
        if ($isObject && !$target instanceof Obj) {
            throw $this->interpreter->error('TypeError', 'Iterated value is no longer an array or object');
        }
    }

    /** How deep in arrays that are references to themselves it may go. */
    private int $depth = 0;

    /** @param list<mixed> $more */
    private function enter(mixed &$item, Lambda $callback, array $more): void
    {
        if (++$this->depth > 200) {
            throw $this->interpreter->error('Error', 'Recursion detected');
        }
        try {
            $this->walk($item, $callback, $more, true);
        } finally {
            $this->depth--;
        }
    }

    /** @param list<mixed> $more */
    private function walkObject(Obj $object, Lambda $callback, array $more, bool $isDeep): void
    {
        $this->interpreter->wake($object);
        foreach ($this->interpreter->listSlots($object) as $key => $def) {
            if (!array_key_exists($key, $object->props)) {
                continue;
            }
            $name = $def === null ? Interpreter::plainKey($key) : match ($def->visibility) {
                'private' => "\0{$this->interpreter->showClass($def->class->name)}\0{$def->name}",
                'protected' => "\0*\0{$def->name}",
                default => $def->name,
            };
            if ($def !== null && $def->isReadonly) {
                throw $this->interpreter->error('Error', "Cannot modify readonly property {$def->class->name}::\${$def->name}");
            }
            if ($isDeep && is_array($object->props[$key])) {
                $this->enter($object->props[$key], $callback, $more);
                continue;
            }
            $values = [];
            $values[] = &$object->props[$key];
            $values[] = $name;
            $this->interpreter->madeReferences = true;
            $this->interpreter->watchReference($object, (string) $key);
            $this->interpreter->callLambda($callback, [...$values, ...$more], true);
        }
    }

    /** What compares two values as the flags of sort() say, objects too. */
    private function comparator(int $flags): \Closure
    {
        $interpreter = $this->interpreter;
        $isLoose = ($flags & SORT_FLAG_CASE) !== 0;
        $text = fn (mixed $value): string => $this->toText($value);
        return match ($flags & ~SORT_FLAG_CASE) {
            SORT_NUMERIC => static fn (mixed $left, mixed $right): int => ($left instanceof Obj ? $interpreter->castTo('float', $left) : (is_array($left) ? (float) (bool) $left : (float) $left))
                <=> ($right instanceof Obj ? $interpreter->castTo('float', $right) : (is_array($right) ? (float) (bool) $right : (float) $right)),
            SORT_STRING => $isLoose ? static fn (mixed $left, mixed $right): int => strcasecmp($text($left), $text($right)) : static fn (mixed $left, mixed $right): int => strcmp($text($left), $text($right)),
            SORT_NATURAL => $isLoose ? static fn (mixed $left, mixed $right): int => strnatcasecmp($text($left), $text($right)) : static fn (mixed $left, mixed $right): int => strnatcmp($text($left), $text($right)),
            5 => static fn (mixed $left, mixed $right): int => strcoll($text($left), $text($right)), // SORT_LOCALE_STRING, a name that PHP 8.6 complains about
            default => static function (mixed $left, mixed $right) use ($interpreter): int {
                // Cases of enums have no order: PHP puts the same ones side by side, behind all other values.
                if ($right instanceof Obj && $interpreter->isCommandLine && $interpreter->classOf($right)->isEnum()) {
                    return $left instanceof Obj && $interpreter->classOf($left)->isEnum() ? spl_object_id($left) <=> spl_object_id($right) : -1;
                }
                return $interpreter->order($left, $right);
            },
        };
    }

    private function toText(mixed $value): string
    {
        return $this->interpreter->toString($value);
    }

    /** sort() and the like, natsort() and array_unique(), where objects are in the array. */
    public function sort(string $name, array &$array, int $flags): mixed
    {
        if ($name === 'natsort' || $name === 'natcasesort') {
            $flags = $name === 'natsort' ? SORT_NATURAL : SORT_NATURAL | SORT_FLAG_CASE;
        }
        $compare = $this->comparator($flags);
        if ($name === 'array_unique') {
            return $this->findUnique($array, $flags, $compare);
        }
        $order = $name === 'rsort' || $name === 'arsort' ? static fn (mixed $left, mixed $right): int => -$compare($left, $right) : $compare; // not the other way round, which differs for values without an order
        return $name === 'sort' || $name === 'rsort' ? usort($array, $order) : uasort($array, $order);
    }

    /**
     * @param array<int|string, mixed> $array
     * @return array<int|string, mixed>
     */
    private function findUnique(array $array, int $flags, \Closure $compare): array
    {
        if ($flags === SORT_STRING) {
            $seen = [];
            foreach ($array as $key => $value) {
                $text = $this->toText($value);
                if (isset($seen["={$text}"])) {
                    unset($array[$key]);
                }
                $seen["={$text}"] = true;
            }
            return $array;
        }
        // PHP sorts them, and keeps the first of those that are the same side by side.
        $sorted = $array;
        uasort($sorted, $compare);
        $last = null;
        foreach ($sorted as $key => $value) {
            if ($last !== null && $compare($last[0], $value) === 0) {
                unset($array[$key]);
            } else {
                $last = [$value];
            }
        }
        return $array;
    }

    /**
     * array_diff(), array_intersect() and those with keys too: they compare values as texts, and give the values themselves.
     *
     * @param list<array<int|string, mixed>> $arrays
     * @return array<int|string, mixed>
     */
    public function compareTexts(string $name, array $arrays): array
    {
        foreach ($arrays as $index => $array) {
            if (!is_array($array)) {
                throw $this->interpreter->error('TypeError', "{$name}(): Argument #" . ($index + 1) . ($index === 0 ? ' ($array)' : '') . ' must be of type array, ' . Types::nameOf($array) . ' given');
            }
        }
        $texts = array_map(fn (array $array) => array_map($this->toText(...), $array), $arrays);
        return array_intersect_key($arrays[0], $name(...$texts));
    }

    /**
     * array_multisort() where objects are in an array.
     *
     * @param array<int, mixed> $args
     */
    public function multisort(array &$args): bool
    {
        $columns = [];
        $isFlagOrder = $isFlagType = false;
        foreach ($args as $index => $argument) {
            if (is_array($argument)) {
                $columns[] = ['index' => $index, 'order' => SORT_ASC, 'type' => SORT_REGULAR];
                $isFlagOrder = $isFlagType = true;
            } elseif (is_int($argument) && in_array($argument, [SORT_ASC, SORT_DESC], true) && $isFlagOrder) {
                $columns[array_key_last($columns)]['order'] = $argument;
                $isFlagOrder = false;
            } elseif (is_int($argument) && !in_array($argument, [SORT_ASC, SORT_DESC], true) && $isFlagType && in_array($argument & ~SORT_FLAG_CASE, [SORT_REGULAR, SORT_NUMERIC, SORT_STRING, SORT_NATURAL, SORT_LOCALE_STRING], true)) {
                $columns[array_key_last($columns)]['type'] = $argument;
                $isFlagType = false;
            } else {
                $where = 'array_multisort(): Argument #' . ($index + 1) . ($index === 0 ? ' ($array)' : '');
                throw is_int($argument) && !in_array($argument, [SORT_ASC, SORT_DESC], true) && !in_array($argument & ~SORT_FLAG_CASE, [SORT_REGULAR, SORT_NUMERIC, SORT_STRING, SORT_NATURAL, SORT_LOCALE_STRING], true)
                    ? $this->interpreter->error('ValueError', "{$where} must be a valid sort flag")
                    : $this->interpreter->error('TypeError', "{$where} must be an array or a sort flag" . (is_int($argument) ? ' that has not already been specified' : ''));
            }
        }
        $size = count($args[$columns[0]['index']]);
        $values = $compares = $names = [];
        foreach ($columns as $column) {
            if (count($args[$column['index']]) !== $size) {
                throw $this->interpreter->error('ValueError', 'Array sizes are inconsistent');
            }
            // Comparing can change the arrays.
            $names[] = array_keys($args[$column['index']]);
            $values[] = array_values($args[$column['index']]);
            $compares[] = $this->comparator($column['type']);
        }
        $order = $size === 0 ? [] : range(0, $size - 1);
        usort($order, static function (int $left, int $right) use ($columns, $values, $compares): int {
            foreach ($columns as $at => $column) {
                $result = $compares[$at]($values[$at][$left], $values[$at][$right]);
                if ($result !== 0) {
                    return $column['order'] === SORT_DESC ? -$result : $result;
                }
            }
            return 0;
        });
        foreach ($columns as $at => $column) {
            $keys = $names[$at];
            $sorted = [];
            foreach ($order as $from) {
                if (is_string($keys[$from])) {
                    $sorted[$keys[$from]] = $values[$at][$from];
                } else {
                    $sorted[] = $values[$at][$from];
                }
            }
            $args[$column['index']] = $sorted;
        }
        return true;
    }

    /** Functions that look at each value of an array, and what they do. */
    public const array LOOKING = ['array_sum' => 'Addition', 'array_product' => 'Multiplication', 'array_flip' => 'string and integer', 'array_count_values' => 'string and integer', 'array_fill_keys' => '', 'array_change_key_case' => ''];

    /**
     * Those functions, where objects or resources are in the array.
     *
     * @param list<mixed> $args
     */
    public function look(string $name, array $args): mixed
    {
        if ($name === 'array_fill_keys') {
            $keys = array_map(fn (mixed $key) => $key instanceof Obj || Interpreter::isResource($key) ? $this->toText($key) : $key, $args[0]);
            return array_fill_keys($keys, $args[1]);
        }
        if ($name === 'array_change_key_case') {
            $changed = [];
            foreach ($args[0] as $key => $value) {
                $changed[is_string($key) ? (($args[1] ?? CASE_LOWER) === CASE_UPPER ? strtoupper($key) : strtolower($key)) : $key] = $value;
            }
            return $changed;
        }
        if ($name === 'array_flip' || $name === 'array_count_values') {
            // The host says of null what it says of an object.
            return $name(array_map(static fn (mixed $value) => $value instanceof Obj ? null : $value, $args[0]));
        }
        $result = $name === 'array_sum' ? 0 : 1;
        foreach ($args[0] as $value) {
            if ($value instanceof Obj || Interpreter::isResource($value)) {
                $this->interpreter->warn("{$name}(): " . self::LOOKING[$name] . ' is not supported on type ' . Types::nameOf($value));
                if ($value instanceof Obj) {
                    continue;
                }
                $value = $this->interpreter->resourceNumber($value);
            }
            $result = $name([$result, $value]);
        }
        return $result;
    }

    public static function hasResources(mixed $value): bool
    {
        foreach (is_array($value) ? $value : [] as $item) {
            if (Interpreter::isResource($item) || (is_array($item) && self::hasResources($item))) {
                return true;
            }
        }
        return false;
    }

    /**
     * array_merge_recursive(), where an object counts as an array of its properties.
     *
     * @param list<array<int|string, mixed>> $arrays
     * @return array<int|string, mixed>
     */
    public function mergeRecursive(array $arrays): array
    {
        $result = [];
        foreach ($arrays as $index => $array) {
            $result = $index === 0 ? $this->mergeInto([], $array, []) : $this->mergeInto($result, $array, []);
        }
        return $result;
    }

    /**
     * @param array<int|string, mixed> $target
     * @param array<int|string, mixed> $source
     * @param array<string, true> $within the references that it is in
     * @return array<int|string, mixed>
     */
    private function mergeInto(array $target, array $source, array $within): array
    {
        foreach ($source as $key => $value) {
            if (is_int($key)) {
                $target[] = $value;
                continue;
            }
            if (!array_key_exists($key, $target)) {
                $target[$key] = &$source[$key];
                continue;
            }
            $id = \ReflectionReference::fromArrayElement($target, $key)?->getId();
            if ($id !== null && isset($within[$id])) {
                throw $this->interpreter->error('Error', 'Recursion detected');
            }
            $old = $target[$key];
            if ($id !== null) {
                // What else refers to it keeps its value.
                $target = self::release($target, $key);
            }
            $old = $old === null ? [null] : $this->interpreter->castTo('array', $old);
            if ($value instanceof Obj || is_array($value)) {
                $old = $this->mergeInto($old, $this->interpreter->castTo('array', $value), $id === null ? $within : $within + [$id => true]);
            } else {
                $old[] = $value;
            }
            $target[$key] = $old;
        }
        return $target;
    }

    /**
     * The array with a value in place of a reference.
     *
     * @param array<int|string, mixed> $items
     * @return array<int|string, mixed>
     */
    private static function release(array $items, string $released): array
    {
        $result = [];
        foreach (array_keys($items) as $key) {
            if ($key === $released) {
                $result[$key] = $items[$key];
            } else {
                $result[$key] = &$items[$key];
            }
        }
        return $result;
    }

    /**
     * array_udiff_assoc() and array_uintersect_assoc(). Those of the host spoil a sort that calls them.
     *
     * @param list<mixed> $args
     * @return array<int|string, mixed>
     */
    public function compareAssoc(bool $isDifference, array $args): array
    {
        $compare = array_pop($args);
        $first = array_shift($args);
        foreach ($first as $key => $value) {
            foreach ($args as $other) {
                $isSame = array_key_exists($key, $other) && (int) $compare($value, $other[$key]) === 0;
                if ($isSame === $isDifference) {
                    unset($first[$key]);
                    break;
                }
            }
        }
        return $first;
    }

    /** current(), next() and the others for an object: they go through its properties. */
    public function point(string $name, Obj $object): mixed
    {
        $interpreter = $this->interpreter;
        if (PHP_VERSION_ID >= 80100) {
            $interpreter->deprecate("{$name}(): Calling {$name}() on an object is deprecated");
        }
        if ($interpreter->classOf($object)->isStub && $object->class !== 'stdClass') {
            throw $interpreter->unsupported("{$name}() of {$object->class} is not modelled");
        }
        $interpreter->wake($object);
        $slots = [];
        foreach ($interpreter->listSlots($object) as $key => $def) {
            $slots[] = [$key, $def === null ? Interpreter::plainKey($key) : match ($def->visibility) {
                'private' => "\0{$interpreter->showClass($def->class->name)}\0{$def->name}",
                'protected' => "\0*\0{$def->name}",
                default => $def->name,
            }];
        }
        $has = static fn (int $at): bool => isset($slots[$at]) && array_key_exists($slots[$at][0], $object->props);
        $this->pointers ??= new \WeakMap();
        $at = $this->pointers[$object] ?? 0;
        $step = $name === 'prev' || $name === 'end' ? -1 : 1;
        if ($name === 'reset' || $name === 'end') {
            $at = $name === 'reset' ? 0 : count($slots) - 1;
        } elseif ($name === 'next' || $name === 'prev') {
            while (isset($slots[$at]) && !$has($at)) {
                $at++;
            }
            $at = isset($slots[$at]) ? $at + $step : $at;
        }
        while (isset($slots[$at]) && !$has($at)) {
            $at += $step;
        }
        $this->pointers[$object] = $at < 0 ? count($slots) : $at;
        if ($name === 'key') {
            return isset($slots[$at]) ? $slots[$at][1] : null;
        }
        return isset($slots[$at]) ? $object->props[$slots[$at][0]] : false;
    }

    /** @var \WeakMap<Obj, int>|null how far these functions are in an object */
    private ?\WeakMap $pointers = null;

    /** Whether a value is a number of BcMath, or an array with one. */
    public static function hasNumbers(mixed $value, int $depth = 0): bool
    {
        if (is_array($value) && $depth < 100) {
            foreach ($value as $item) {
                if ((is_array($item) || $item instanceof Obj) && self::hasNumbers($item, $depth + 1)) {
                    return true;
                }
            }
            return false;
        }
        return HostObjects::isNumber($value);
    }

    /** Whether an array has a value that only the interpreter can compare. */
    public static function hasObjects(mixed $value, int $depth = 0): bool
    {
        // An array can be in itself.
        if (is_array($value) && $depth < 100) {
            foreach ($value as $item) {
                if ($item instanceof Obj || (is_array($item) && self::hasObjects($item, $depth + 1))) {
                    return true;
                }
            }
        }
        return $value instanceof Obj;
    }
}
