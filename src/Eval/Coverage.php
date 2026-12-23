<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\FunctionDef;
use TlaPhp\Syntax\Span;

/**
 * Counts how many times each expression is evaluated, for -coverage.
 *
 * When it is on, Compiler wraps the code of each expression to count it in the
 * current frame, and calls change the frame. What makes later evaluations rarer than in
 * TLC, such as remembering results, is turned off. When it is off nothing is wrapped.
 *
 * A counter is a number, its slot. Slot 0 belongs to the frame `off`: what
 * TLC does not count, such as constants and temporal properties.
 */
final class Coverage
{
    /** Slots of a root that are no expression: see CoverageReport. */
    public const string TAKEN = '#taken';
    public const string OTHER = '#other';
    private const string SUBSTITUTIONS = '#substitutions';

    public CoverageFrame $frame;
    public readonly CoverageFrame $off;
    /** @var array<int, int> by slot, since the last take */
    public array $counts = [];
    /** @var array<int, int> by slot, those given to add */
    public array $totals = [];
    /** How many states were generated, to tell whether something led to one. */
    public int $emitted = 0;
    /** @var array{CoverageFrame, int} the last conjunct of the initial predicate that was satisfied: its frame and slot */
    public array $leaf;
    /** @var array<string, CoverageFrame> */
    public array $roots = [];
    /** @var list<CoverageFrame> by id */
    private array $frames = [];
    /** @var list<array{CoverageFrame, string}> the frame and expression of each slot */
    private array $slots = [];

    public function __construct()
    {
        $this->off = $this->frame = $this->frames[] = new CoverageFrame(0, null, '', '');
        $this->slots[] = [$this->off, ''];
        $this->leaf = [$this->off, 0];
    }

    /** What tells an expression from the others: no two of the same class start at the same place. */
    public static function key(object $node): string
    {
        return self::callKey($node->span) . strrchr($node::class, '\\');
    }

    public static function callKey(Span $span): string
    {
        return "{$span->file}:{$span->line}:{$span->column}";
    }

    public function root(string $name): CoverageFrame
    {
        return $this->roots[$name] ??= $this->frames[] = new CoverageFrame(count($this->frames), null, $name, $name);
    }

    /** The frame, under the predicate being checked, of what instances put in place of the names of their modules. */
    public function substitutions(?CoverageFrame $from = null): CoverageFrame
    {
        return $this->enter(($from ?? $this->frame)->root(), self::SUBSTITUTIONS, self::SUBSTITUTIONS);
    }

    /** The frame of a call made from another. */
    public function enter(CoverageFrame $from, string $call, string $definition): CoverageFrame
    {
        if ($from === $this->off) {
            return $from;
        }
        if (isset($from->children[$call])) {
            return $from->children[$call];
        }
        for ($frame = $from; $frame !== null; $frame = $frame->parent) {
            if ($frame->definition === $definition) {
                return $from->children[$call] = $frame;
            }
        }
        return $from->children[$call] = $this->frames[] = new CoverageFrame(count($this->frames), $from, $call, $definition);
    }

    public function slotOf(CoverageFrame $frame, string $key): int
    {
        if ($frame === $this->off) {
            return 0;
        }
        if (!isset($frame->slots[$key])) {
            $frame->slots[$key] = count($this->slots);
            $this->slots[] = [$frame, $key];
        }
        return $frame->slots[$key];
    }

    public function count(int $slot, int $times = 1): void
    {
        $this->counts[$slot] = ($this->counts[$slot] ?? 0) + $times;
    }

    /** @return \Closure code that also counts the expression, in the frame of that moment */
    public function counting(Expr|FunctionDef $expr, \Closure $code): \Closure
    {
        $key = self::key($expr);
        return function (array $locals) use ($code, $key) {
            $slot = $this->frame->slots[$key] ?? $this->slotOf($this->frame, $key);
            $this->counts[$slot] = ($this->counts[$slot] ?? 0) + 1;
            return $code($locals);
        };
    }

    /**
     * Code to run later that counts in the frame of now.
     *
     * @param \Closure(mixed): mixed $code
     */
    public function bind(\Closure $code): \Closure
    {
        $frame = $this->frame;
        return function (mixed $argument) use ($frame, $code) {
            $outer = $this->frame;
            $this->frame = $frame;
            try {
                return $code($argument);
            } finally {
                $this->frame = $outer;
            }
        };
    }

    /**
     * @template T
     * @param \Closure(): T $code
     * @return T
     */
    public function within(CoverageFrame $frame, \Closure $code): mixed
    {
        $outer = $this->frame;
        $this->frame = $frame;
        try {
            return $code();
        } finally {
            $this->frame = $outer;
        }
    }

    /**
     * Runs the body of an operator or function in the frame of a call at `$span`.
     *
     * @template T
     * @param \Closure(): T $code
     * @return T
     */
    public function call(Span $span, object $body, \Closure $code): mixed
    {
        return $this->within($this->enter($this->frame, self::callKey($span), self::key($body)), $code);
    }

    // Totals

    /** @return array<int, int> the counts since the last call, by slot */
    public function take(): array
    {
        $counts = $this->counts;
        $this->counts = [];
        return $counts;
    }

    /** @param array<int, int> $counts */
    public function add(array $counts): void
    {
        foreach ($counts as $slot => $count) {
            $this->totals[$slot] = ($this->totals[$slot] ?? 0) + $count;
        }
    }

    public function total(CoverageFrame $frame, string $key): int
    {
        return $this->totals[$frame->slots[$key] ?? -1] ?? 0;
    }

    // Between processes

    /** @return array{int, int} how many frames and slots there are, for describe */
    public function size(): array
    {
        return [count($this->frames), count($this->slots)];
    }

    /**
     * The frames and slots made after `$since`, as arrays of scalars that read understands.
     *
     * @param array{int, int} $since
     * @return array{array<int, array{int|null, string, string}>, array<int, array{int, string}>}
     */
    public function describe(array $since = [1, 1]): array
    {
        return [
            array_map(static fn (CoverageFrame $frame) => [$frame->parent?->id, $frame->call, $frame->definition], array_slice($this->frames, $since[0], null, true)),
            array_map(static fn (array $slot) => [$slot[0]->id, $slot[1]], array_slice($this->slots, $since[1], null, true)),
        ];
    }

    /**
     * Finds or makes the frames and slots that another process described.
     *
     * @param array{array<int, array{int|null, string, string}>, array<int, array{int, string}>} $described
     * @param array{array<int, int>, array<int, int>} $known receives the id here of each frame, and of each slot, there; the same when missing
     */
    public function read(array $described, array &$known): void
    {
        foreach ($described[0] as $id => [$parent, $call, $definition]) {
            $known[0][$id] = ($parent === null ? $this->root($call) : $this->enter($this->frames[$known[0][$parent] ?? $parent], $call, $definition))->id;
        }
        foreach ($described[1] as $slot => [$frame, $key]) {
            $known[1][$slot] = $this->slotOf($this->frames[$known[0][$frame] ?? $frame], $key);
        }
    }
}
