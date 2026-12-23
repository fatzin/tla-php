<?php

declare(strict_types=1);

namespace TlaPhp\Syntax;

/**
 * Precedence ranges from Specifying Systems, table 6 (as SANY applies them).
 *
 * Each operator has a range `low..high`. In `a op1 b op2 c`, op2 binds tighter
 * when its low end is above op1's high end, looser when its high end is below
 * op1's low end. Overlapping ranges are a syntax error unless both operators are
 * the same left-associative operator.
 */
final class Operators
{
    /** @var array<string, array{int, int, bool}> low, high, left-associative */
    public const array INFIX = [
        '=>' => [1, 1, false],
        '<=>' => [2, 2, false], '~>' => [2, 2, false], '-+->' => [2, 2, false],
        '/\\' => [3, 3, true], '\/' => [3, 3, true],
        '=' => [5, 5, false], '/=' => [5, 5, false], '<' => [5, 5, false], '>' => [5, 5, false],
        '<=' => [5, 5, false], '>=' => [5, 5, false],
        '\in' => [5, 5, false], '\notin' => [5, 5, false],
        '\subseteq' => [5, 5, false], '\subset' => [5, 5, false],
        '\supseteq' => [5, 5, false], '\supset' => [5, 5, false],
        '-|' => [5, 5, false], '::=' => [5, 5, false], ':=' => [5, 5, false], '=|' => [5, 5, false],
        '|-' => [5, 5, false], '|=' => [5, 5, false],
        '\prec' => [5, 5, false], '\preceq' => [5, 5, false], '\succ' => [5, 5, false], '\succeq' => [5, 5, false],
        '\sim' => [5, 5, false], '\simeq' => [5, 5, false], '\approx' => [5, 5, false], '\asymp' => [5, 5, false],
        '\cong' => [5, 5, false], '\doteq' => [5, 5, false], '\propto' => [5, 5, false],
        '\sqsubset' => [5, 5, false], '\sqsubseteq' => [5, 5, false],
        '\sqsupset' => [5, 5, false], '\sqsupseteq' => [5, 5, false],
        '\ll' => [5, 5, false], '\gg' => [5, 5, false],
        '\cdot' => [5, 14, true],
        '@@' => [6, 6, true],
        ':>' => [7, 7, false], '<:' => [7, 7, false],
        '\cap' => [8, 8, true], '\cup' => [8, 8, true], '\\' => [8, 8, false],
        '..' => [9, 9, false], '...' => [9, 9, false],
        '!!' => [9, 13, false], '$' => [9, 13, true], '$$' => [9, 13, true], '??' => [9, 13, true],
        '##' => [9, 13, true], '\sqcap' => [9, 13, true], '\sqcup' => [9, 13, true], '\uplus' => [9, 13, true],
        '\wr' => [9, 14, false],
        '+' => [10, 10, true], '++' => [10, 10, true], '(+)' => [10, 10, true],
        '%' => [10, 11, false], '%%' => [10, 11, true], '|' => [10, 11, true], '||' => [10, 11, true],
        '\X' => [10, 13, true],
        '-' => [11, 11, true], '--' => [11, 11, true], '(-)' => [11, 11, true],
        '*' => [13, 13, true], '**' => [13, 13, true], '/' => [13, 13, false], '//' => [13, 13, false],
        '\o' => [13, 13, true], '\div' => [13, 13, false], '&' => [13, 13, true], '&&' => [13, 13, true],
        '(.)' => [13, 13, true], '(/)' => [13, 13, false], '(\X)' => [13, 13, true],
        '\bigcirc' => [13, 13, true], '\bullet' => [13, 13, true], '\star' => [13, 13, true],
        '^' => [14, 14, false], '^^' => [14, 14, false],
    ];

    /**
     * Prefix operators. Unary minus is stored as `-.`, its name in definitions.
     *
     * @var array<string, array{int, int}>
     */
    public const array PREFIX = [
        '~' => [4, 4], 'ENABLED' => [4, 15], 'UNCHANGED' => [4, 15], '[]' => [4, 15], '<>' => [4, 15],
        'SUBSET' => [8, 8], 'UNION' => [8, 8], 'DOMAIN' => [9, 9], '-.' => [12, 12],
    ];

    /** @var list<string> */
    public const array POSTFIX = ["'", '^+', '^*', '^#'];

    /** Prefix operators a module may define. */
    public const array DEFINABLE_PREFIX = ['-.', '~', '[]', '<>'];
}
