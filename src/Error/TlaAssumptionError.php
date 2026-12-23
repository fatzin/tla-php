<?php

declare(strict_types=1);

namespace TlaPhp\Error;

use TlaPhp\Syntax\Span;

/** An ASSUME that is FALSE or cannot be evaluated. TLC exits with 10. */
final class TlaAssumptionError extends TlaError
{
    public function __construct(string $message, public readonly ?Span $span = null)
    {
        parent::__construct($span === null ? $message : "{$span}: {$message}");
    }

    public function getExitCode(): int
    {
        return 10;
    }
}
