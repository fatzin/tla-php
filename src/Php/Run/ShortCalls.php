<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * min() and max() of two values. Since PHP 8.4 a call that is written out goes a short way, which gives the other one
 * of two that are equal: min() of the numbers 1.0 and 1.00 is 1.00, and is 1.0 when it goes the long way. The same goes for
 * 1 and 1.0. In a namespace, where a name may stand for a function of its own, a call inside of the arguments of a call that
 * could go the short way goes the long way.
 */
final class ShortCalls
{
    /** The functions with a short way, and with how many arguments: at least, and at most. */
    private const array FUNCTIONS = [
        'class_exists' => [1, 2], 'dechex' => [1, 1], 'dirname' => [1, 2], 'implode' => [1, 2], 'in_array' => [2, 3], 'is_numeric' => [1, 1], 'max' => [2, 2],
        'min' => [2, 2], 'preg_match' => [2, 2], 'preg_replace' => [3, 3], 'property_exists' => [2, 2], 'str_contains' => [2, 2], 'str_replace' => [3, 3],
        'str_starts_with' => [2, 2], 'strpos' => [2, 3], 'strstr' => [2, 3], 'strtr' => [2, 3], 'substr' => [2, 3], 'trim' => [1, 2],
    ];

    /**
     * Marks the calls that go the long way.
     *
     * @param array<mixed> $nodes
     */
    public static function mark(array $nodes, bool $isInside = false): void
    {
        foreach ($nodes as $node) {
            if (is_array($node)) {
                self::mark($node, $isInside);
            } elseif ($node instanceof Node) {
                $isLong = false;
                if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name && $node->name->getAttribute('namespacedName') !== null) {
                    if ($isInside) {
                        $node->setAttribute('isLong', true);
                    }
                    $isLong = self::hasShortWay($node);
                }
                // A function in there is one of its own.
                $isBelow = !$node instanceof Node\FunctionLike && !$node instanceof Node\Stmt\ClassLike && ($isInside || $isLong);
                self::mark(array_map(static fn (string $name) => $node->$name, $node->getSubNodeNames()), $isBelow);
            }
        }
    }

    private static function hasShortWay(Expr\FuncCall $call): bool
    {
        $most = $call->name instanceof Node\Name ? self::FUNCTIONS[$call->name->toLowerString()] ?? null : null;
        return $most !== null && count($call->args) >= $most[0] && count($call->args) <= $most[1] && self::isPlain($call);
    }

    /** Whether each argument is written there, without its name. */
    private static function isPlain(Expr\FuncCall $call): bool
    {
        foreach ($call->args as $arg) {
            if (!$arg instanceof Node\Arg || $arg->unpack || $arg->name !== null) {
                return false;
            }
        }
        return true;
    }

    /** Whether a call of min() or max() goes the short way. */
    public static function isShort(string $name, Expr\FuncCall $call): bool
    {
        return PHP_VERSION_ID >= 80400 && count($call->args) === 2 && $call->name instanceof Node\Name && in_array(strtolower($name), ['min', 'max'], true)
            && $call->getAttribute('isLong') !== true && self::isPlain($call);
    }
}
