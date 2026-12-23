<?php

declare(strict_types=1);

namespace TlaPhp\Php\Start;

/** Something a method does that other processes can see, or that depends on what they did. */
final class Effect
{
    /**
     * @param string $kind read, lock (with the text `outside` for one that is not in the database), claim (the write after it says by its number of rows whether it did it),
     *   decide, compute, write, begin, commit, send, call, branch or transaction
     * @param list<list<Effect>> $paths of a branch: what each of its ways does; of a transaction: what is inside
     * @param list<bool> $ends of a branch: whether each way leaves the method
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $file,
        public readonly int $line,
        public readonly string $text = '',
        public readonly array $paths = [],
        public readonly array $ends = [],
    ) {
        $this->size = $kind === 'transaction' || $kind === 'branch' ? 2 + array_sum(array_map(self::measure(...), $paths)) : 1;
    }

    /** How many there are in it, itself included. */
    private readonly int $size;

    /** @param list<Effect> $effects how many flatten() would make of them, or a few more */
    public static function measure(array $effects): int
    {
        return array_sum(array_map(static fn (Effect $effect) => $effect->size, $effects));
    }

    /**
     * Each place once, without the ways to it, for a method that does too much to follow them all.
     *
     * @param list<Effect> $effects
     * @return list<Effect>
     */
    public static function shorten(array $effects): array
    {
        $kept = [];
        foreach (self::flatten($effects) as $effect) {
            $kept["{$effect->kind} {$effect->file} {$effect->line} {$effect->text}"] ??= $effect;
        }
        return array_values($kept);
    }

    /** @param list<Effect> $effects */
    public static function readsSomething(array $effects): bool
    {
        foreach ($effects as $effect) {
            if ($effect->kind === 'read' && $effect->text !== '') {
                return true;
            }
            foreach ($effect->paths as $path) {
                if (self::readsSomething($path)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Everything in the order of the text, as if every way of a branch was taken.
     *
     * @param list<Effect> $effects
     * @return list<Effect>
     */
    public static function flatten(array $effects): array
    {
        $flat = [];
        foreach ($effects as $effect) {
            if ($effect->kind === 'transaction') {
                array_push($flat, new Effect('begin', $effect->file, $effect->line), ...[...self::flatten($effect->paths[0]), new Effect('commit', $effect->file, $effect->line)]);
            } elseif ($effect->kind === 'branch') {
                foreach ($effect->paths as $path) {
                    array_push($flat, ...self::flatten($path));
                }
            } else {
                $flat[] = $effect;
            }
        }
        return $flat;
    }

    /**
     * The writes of the way through a method that has the most of them, where those of one transaction count once.
     *
     * @param list<Effect> $effects
     * @return list<Effect>
     */
    public static function countWrites(array $effects): array
    {
        $isOpen = false;
        [$through, $ended] = self::walk($effects, $isOpen);
        return $through === null || count($ended) > count($through) ? $ended : $through;
    }

    /**
     * @param list<Effect> $effects
     * @return array{list<Effect>|null, list<Effect>} of the longest way that goes on, if one does, and of the longest that ends here
     */
    private static function walk(array $effects, bool &$isOpen): array
    {
        $now = [];
        $ended = [];
        $isCounted = false;
        foreach ($effects as $effect) {
            if ($effect->kind === 'begin') {
                [$isOpen, $isCounted] = [true, false];
            } elseif ($effect->kind === 'commit') {
                $isOpen = false;
            } elseif ($effect->kind === 'write') {
                if (!$isOpen || !$isCounted) {
                    $now[] = $effect;
                }
                $isCounted = $isOpen;
            } elseif ($effect->kind === 'transaction') {
                $writes = $isOpen ? [] : self::flatten($effect->paths[0]);
                foreach ($writes as $one) {
                    if ($one->kind === 'write') {
                        $now[] = $one;
                        break;
                    }
                }
            } elseif ($effect->kind === 'branch') {
                $longest = null;
                foreach ($effect->paths as $index => $path) {
                    $isOpenThere = $isOpen;
                    [$through, $stopped] = self::walk($path, $isOpenThere);
                    if ($isOpen && $isCounted) {
                        [$through, $stopped] = [$through === null ? null : [], []];
                    }
                    if (count($now) + count($stopped) > count($ended)) {
                        $ended = [...$now, ...$stopped];
                    }
                    if ($effect->ends[$index] ?? false) {
                        if ($through !== null && count($now) + count($through) > count($ended)) {
                            $ended = [...$now, ...$through];
                        }
                    } elseif ($through !== null && ($longest === null || count($through) > count($longest))) {
                        $longest = $through;
                    }
                }
                if ($longest === null) {
                    return [null, $ended];
                }
                array_push($now, ...$longest);
                $isCounted = $isCounted || ($isOpen && $longest !== []);
            }
        }
        return [$now, $ended];
    }
}
