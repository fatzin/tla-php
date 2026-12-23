<?php

declare(strict_types=1);

namespace TlaPhp\Error;

use TlaPhp\Syntax\Span;

/** Evaluating an expression failed, e.g. a type mismatch or an overflow. TLC exits with 75. */
final class TlaEvaluationError extends TlaError
{
    public function __construct(string $message, public readonly ?Span $span = null)
    {
        parent::__construct($span === null ? $message : "{$span}: {$message}");
    }

    public function withSpan(Span $span): self
    {
        return $this->span === null ? new self($this->getMessage(), $span) : $this;
    }

    public function getExitCode(): int
    {
        return 75;
    }
}
