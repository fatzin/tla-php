<?php

declare(strict_types=1);

namespace TlaPhp\Syntax;

/**
 * Where the parts of a module start and end, as SANY tells it: the syntax tree
 * only keeps where each begins. The parser fills it in when it is given one;
 * coverage statistics need it.
 *
 * An extent is [first line, first column, last line, last column].
 */
final class Extents
{
    /** @var \WeakMap<object, array{int, int, int, int}> */
    private \WeakMap $nodes;
    /** @var \WeakMap<object, array<array-key, array{int, int, int, int}>> */
    private \WeakMap $parts;

    public function __construct()
    {
        $this->nodes = new \WeakMap();
        $this->parts = new \WeakMap();
    }

    /**
     * The first extent given for a node stays: parentheses around it, read later, are not part of it.
     *
     * @param array{int, int, int, int} $extent
     */
    public function add(object $node, array $extent): void
    {
        $this->nodes[$node] ??= $extent;
    }

    /**
     * A piece of a node that is no node itself, such as `a |-> 1`.
     *
     * @param array{int, int, int, int} $extent
     */
    public function addPart(object $node, int|string $part, array $extent): void
    {
        $this->parts[$node] = [...$this->parts[$node] ?? [], $part => $extent];
    }

    /** @return array{int, int, int, int}|null */
    public function of(object $node, int|string|null $part = null): ?array
    {
        return $part === null ? $this->nodes[$node] ?? null : $this->parts[$node][$part] ?? null;
    }

    /**
     * As TLC prints a location.
     *
     * @param array{int, int, int, int} $extent
     */
    public static function format(array $extent, string $module): string
    {
        return "line {$extent[0]}, col {$extent[1]} to line {$extent[2]}, col {$extent[3]} of module {$module}";
    }

    public static function moduleOf(Span $span): string
    {
        return (string) preg_replace('/\.tla$/', '', basename($span->file));
    }
}
