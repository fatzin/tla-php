<?php

declare(strict_types=1);

namespace TlaPhp\Api;

/**
 * One step of a counterexample.
 *
 * @api
 */
final readonly class Step
{
    /**
     * @internal
     * @param list<string> $changes
     */
    public function __construct(
        /** Who did it, such as `redeem #2`. Null for a class and for a specification, which have no processes. */
        public ?string $process,
        /** What it did: a statement of SQL, a call such as `withdraw(amount: 1)`, or an action of TLA+. */
        public string $action,
        /** What came back, or null for nothing. */
        public ?string $result = null,
        public ?string $file = null,
        public ?int $line = null,
        /** @var list<string> each value that is another one after it, such as `coupons 1: used 0 -> 1`. The first step has all of them */
        public array $changes = [],
    ) {
    }

    /**
     * What changed between two states.
     *
     * @internal
     * @param array<string, string> $before empty for the first one
     * @param array<string, string> $after
     * @return list<string>
     */
    public static function compare(array $before, array $after): array
    {
        $changes = [];
        foreach ($after as $name => $value) {
            if (!array_key_exists($name, $before)) {
                $changes[] = "{$name} = {$value}";
            } elseif ($before[$name] !== $value) {
                $changes[] = "{$name}: {$before[$name]} -> {$value}";
            }
        }
        foreach (array_diff_key($before, $after) as $name => $value) {
            $changes[] = "{$name}: {$value} -> nothing";
        }
        return $changes;
    }
}
