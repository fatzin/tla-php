<?php

declare(strict_types=1);

namespace TlaPhp\Check;

/** An expression in the tree that CoverageReport prints, below the one it is part of. */
final class CoverageNode
{
    /** Whether one line may stand for an expression and its parts. Only scripts/compare-with-tlc.php needs all the lines. */
    public static bool $isShort = true;

    /** @var list<self> in the order SANY keeps them; an operator passed as an argument is also under each of its calls */
    public array $children = [];
    /** @var array<int, true>|null the different counts found below, once asked for */
    private ?array $below = null;

    public function __construct(
        public readonly string $location,
        public int $count,
        /** An assignment of a next-state action, which is shown even when it never happened. */
        public readonly bool $isAssignment = false,
        public readonly bool $isUnchanged = false,
        /** `/\`, `\/`, `\E`, IF, a call: what an action is made of, as opposed to a condition. */
        public readonly string $kind = '',
    ) {
    }

    /**
     * The lines of this node and of those below it, as TLC's OpApplNodeWrapper
     * prints them: one line stands for a whole expression when all of it was
     * evaluated equally often.
     *
     * @return list<string>
     */
    public function lines(int $level = 0): array
    {
        $below = $this->countsBelow();
        if (!self::$isShort) {
            // What the line would be if it stood for the parts comes after it.
            $counts = array_unique([$this->count, $this->count === 0 || $this->isUnchanged ? max([0, ...array_keys($below)]) : $this->count]);
            return array_merge(
                array_map(fn (int $count) => $this->line($level, $count), $counts),
                ...array_map(static fn (self $child) => $child->lines($level + 1), $this->children),
            );
        }
        if ($this->isUnchanged) {
            unset($below[0]);
            return [$this->line($level, max($this->count, array_key_first($below) ?? 0))];
        }
        $isShown = $this->count > 0 || $this->isAssignment;
        if ($below === []) {
            return $isShown ? [$this->line($level, $this->count)] : [];
        }
        if (count($below) === 1) {
            $count = array_key_first($below);
            if (!$this->isAssignment && $this->count === 0 && $count > 0) {
                return [$this->line($level, $count)];
            }
            if ($count === $this->count && $count > 0) {
                return [$this->line($level, $count)];
            }
        }
        $lines = $isShown ? [$this->line($level++, $this->count)] : [];
        foreach ($this->children as $child) {
            array_push($lines, ...$child->lines($level));
        }
        return $lines;
    }

    /** @return array<int, true> */
    private function countsBelow(): array
    {
        if ($this->below === null) {
            $this->below = [];
            foreach ($this->children as $child) {
                if ($child->count > 0 || $child->isAssignment || $child->isUnchanged) {
                    $this->below[$child->count] = true;
                }
                $this->below += $child->countsBelow();
            }
        }
        return $this->below;
    }

    /** Whether it says something about the next state, as an action does. */
    public function hasAssignment(): bool
    {
        return $this->isAssignment || $this->isUnchanged || array_filter($this->children, static fn (self $child) => $child->hasAssignment()) !== [];
    }

    public function wasReached(): bool
    {
        return $this->count > 0 || array_filter($this->children, static fn (self $child) => $child->wasReached()) !== [];
    }

    private function line(int $level, int $count): string
    {
        return '  ' . str_repeat('|', $level) . "{$this->location}: {$count}";
    }
}
