<?php

declare(strict_types=1);

namespace TlaPhp\Php;

/**
 * The TLA+ formula a method body becomes: a decision tree with shared parts.
 *
 * - Leaf: an expression, or the assignments that end an action.
 * - Branch: IF.
 * - LetTree: a LET definition, with parameters when several paths go on the same
 *   way with different values, and recursive for loops.
 * - Hole: a point the translation goes on from, filled later.
 */
abstract class Tree
{
    public static function leaf(string $text): Tree
    {
        return new Leaf($text);
    }

    /** The tree without holes, unused definitions, and definitions used once by something short. */
    abstract public function simplify(): Tree;

    /** How many times a name is evaluated; a use inside a definition with parameters counts twice. */
    abstract public function countUses(string $name): int;

    abstract public function substitute(string $name, string $text): Tree;

    /** The tree as one line. */
    abstract public function toInline(): string;

    /** The tree as lines, the first one without indentation. */
    abstract public function toText(string $indent = ''): string;
}
