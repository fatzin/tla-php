<?php

declare(strict_types=1);

namespace TlaPhp\Check;

/**
 * A compiled piece of an action or initial predicate. It receives the locals
 * and the variables assigned so far.
 *
 * Most pieces have at most one outcome: they test something or assign a
 * variable, and return the variables assigned after them, or null when they do
 * not hold. The others (`\E`, `\/`, `x' \in S`) call a continuation with each
 * outcome.
 */
final readonly class Step
{
    private function __construct(
        public bool $isBranching,
        /** (locals, assigned) => assigned|null, or (locals, assigned, continuation) => void */
        public \Closure $code,
    ) {
    }

    /** @param \Closure(array<string, mixed>, array<string, \TlaPhp\Value\Value>): ?array<string, \TlaPhp\Value\Value> $code */
    public static function single(\Closure $code): self
    {
        return new self(false, $code);
    }

    public static function branching(\Closure $code): self
    {
        return new self(true, $code);
    }

    /** The code in the form that takes a continuation. */
    public function toBranching(): \Closure
    {
        if ($this->isBranching) {
            return $this->code;
        }
        $code = $this->code;
        return static function (array $locals, array $assigned, \Closure $continue) use ($code): void {
            $assigned = $code($locals, $assigned);
            if ($assigned !== null) {
                $continue($assigned);
            }
        };
    }

    /** This step, then another with the same locals. */
    public function then(self $next): self
    {
        $first = $this->code;
        $second = $next->code;
        if (!$this->isBranching && !$next->isBranching) {
            return self::single(static function (array $locals, array $assigned) use ($first, $second) {
                $assigned = $first($locals, $assigned);
                return $assigned === null ? null : $second($locals, $assigned);
            });
        }
        if (!$this->isBranching) {
            return self::branching(static function (array $locals, array $assigned, \Closure $continue) use ($first, $second): void {
                $assigned = $first($locals, $assigned);
                if ($assigned !== null) {
                    $second($locals, $assigned, $continue);
                }
            });
        }
        if (!$next->isBranching) {
            return self::branching(static function (array $locals, array $assigned, \Closure $continue) use ($first, $second): void {
                $first($locals, $assigned, static function (array $assigned) use ($second, $locals, $continue): void {
                    $assigned = $second($locals, $assigned);
                    if ($assigned !== null) {
                        $continue($assigned);
                    }
                });
            });
        }
        return self::branching(static function (array $locals, array $assigned, \Closure $continue) use ($first, $second): void {
            $first($locals, $assigned, static function (array $assigned) use ($second, $locals, $continue): void {
                $second($locals, $assigned, $continue);
            });
        });
    }

    /**
     * This step with other locals.
     *
     * @param \Closure(array<string, mixed>, array<string, \TlaPhp\Value\Value>): array<string, mixed> $rebind
     */
    public function within(\Closure $rebind): self
    {
        $code = $this->code;
        return $this->isBranching
            ? self::branching(static fn (array $locals, array $assigned, \Closure $continue) => $code($rebind($locals, $assigned), $assigned, $continue))
            : self::single(static fn (array $locals, array $assigned) => $code($rebind($locals, $assigned), $assigned));
    }

    /**
     * One of several steps, picked by `$pick`, which returns its position.
     *
     * @param \Closure(array<string, mixed>, array<string, \TlaPhp\Value\Value>): int $pick
     * @param list<self> $steps
     */
    public static function choice(\Closure $pick, array $steps): self
    {
        if (array_filter($steps, static fn (self $step) => $step->isBranching) === []) {
            $codes = array_map(static fn (self $step) => $step->code, $steps);
            return self::single(static fn (array $locals, array $assigned) => $codes[$pick($locals, $assigned)]($locals, $assigned));
        }
        $codes = array_map(static fn (self $step) => $step->toBranching(), $steps);
        return self::branching(static fn (array $locals, array $assigned, \Closure $continue) => $codes[$pick($locals, $assigned)]($locals, $assigned, $continue));
    }
}
