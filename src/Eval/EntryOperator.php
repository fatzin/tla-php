<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

use TlaPhp\Syntax\Span;
use TlaPhp\Value\Value;

/** A named operator passed as an argument, such as `Test` in `SelectSeq(s, Test)`. */
final class EntryOperator extends OperatorValue
{
    /** @param array{CoverageFrame, Span}|null $passed with -coverage, where it was passed as an argument, which is where its body counts */
    public function __construct(private readonly string $name, public readonly Entry $entry, public readonly ?array $passed = null)
    {
    }

    public function getArity(): int
    {
        return match (true) {
            $this->entry instanceof DefinedOperator => count($this->entry->definition->params),
            $this->entry instanceof BuiltinOperator => $this->entry->arity,
            $this->entry instanceof DeclaredConstant => $this->entry->arity,
            default => 0,
        };
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function call(Evaluator $evaluator, array $args, Span $span): Value
    {
        if ($this->passed !== null && $evaluator->coverage !== null) {
            return $evaluator->coverage->within($this->passed[0], fn () => $evaluator->callEntry($this->name, $this->entry, $args, $this->passed[1]));
        }
        return $evaluator->callEntry($this->name, $this->entry, $args, $span);
    }

    public function passedAt(Span $span, Coverage $coverage): self
    {
        return $this->passed !== null ? $this : new self($this->name, $this->entry, [$coverage->frame, $span]);
    }
}
