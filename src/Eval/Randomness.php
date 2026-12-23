<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use TlaPhp\Value\FunctionSetValue;
use TlaPhp\Value\PowerSetValue;
use TlaPhp\Value\ProductSetValue;
use TlaPhp\Value\RecordSetValue;
use TlaPhp\Value\RecordValue;
use TlaPhp\Value\SetValue;
use TlaPhp\Value\TupleValue;
use TlaPhp\Value\Value;
use TlaPhp\Value\Values;

/**
 * The choices of RandomElement. They depend only on the seed and on what is
 * being evaluated (a constant, the successors of a state), called the context,
 * so a run can be repeated, with any number of workers.
 */
final class Randomness
{
    private string $context = '';
    /** Created at the first choice in a context: most contexts make none. */
    private ?Randomizer $generator = null;

    public function __construct(public readonly int $seed)
    {
    }

    /** A number from 0 to $count - 1. */
    public function pick(int $count): int
    {
        $this->generator ??= new Randomizer(new Xoshiro256StarStar(hash('sha256', "{$this->seed}\x00{$this->context}", true)));
        return $this->generator->getInt(0, $count - 1);
    }

    /**
     * An element of a set, each as likely as any other. Those of sets such as
     * `[S -> T]` are put together from choices in S and T, not enumerated.
     */
    public function pickElement(SetValue $set): ?Value
    {
        if ($set instanceof PowerSetValue) {
            return Values::makeSet(array_values(array_filter($set->base->getElements(), fn () => $this->pick(2) === 1)));
        }
        if ($set instanceof FunctionSetValue || $set instanceof RecordSetValue || $set instanceof ProductSetValue) {
            $domain = $set instanceof FunctionSetValue ? $set->domain->getElements() : [];
            $sets = match (true) {
                $set instanceof FunctionSetValue => array_fill(0, count($domain), $set->range),
                $set instanceof RecordSetValue => $set->fields,
                default => $set->sets,
            };
            $values = [];
            foreach ($sets as $key => $choices) {
                $values[$key] = $this->pickElement($choices);
                if ($values[$key] === null) {
                    return null;
                }
            }
            return match (true) {
                $set instanceof FunctionSetValue => Values::makeFunction($domain, $values),
                $set instanceof RecordSetValue => new RecordValue($values),
                default => new TupleValue($values),
            };
        }
        $elements = $set->getElements();
        return $elements === [] ? null : $elements[$this->pick(count($elements))];
    }

    /** About how many elements a set has, without enumerating one such as `[S -> T]`. */
    public static function estimateSize(SetValue $set): float
    {
        return match (true) {
            $set instanceof PowerSetValue => 2.0 ** self::estimateSize($set->base),
            $set instanceof FunctionSetValue => self::estimateSize($set->range) ** self::estimateSize($set->domain),
            $set instanceof RecordSetValue => array_product(array_map(self::estimateSize(...), array_values($set->fields))),
            $set instanceof ProductSetValue => array_product(array_map(self::estimateSize(...), $set->sets)),
            default => (float) $set->size(),
        };
    }

    /**
     * Starts the choices of a context.
     *
     * @return array{string, Randomizer|null} the context left, for leave
     */
    public function enter(string $context): array
    {
        $previous = [$this->context, $this->generator];
        $this->context = $context;
        $this->generator = null;
        return $previous;
    }

    /** @param array{string, Randomizer|null} $previous */
    public function leave(array $previous): void
    {
        [$this->context, $this->generator] = $previous;
    }
}
