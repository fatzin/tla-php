<?php

declare(strict_types=1);

namespace TlaPhp\Error;

use TlaPhp\Syntax\Span;

/** `Assert(FALSE, msg)` from the TLC module. TLC exits with 14. */
final class TlaAssertionError extends TlaError
{
    public function __construct(string $message, public readonly ?Span $span = null)
    {
        parent::__construct($span === null ? $message : "{$span}: {$message}");
    }

    public function getExitCode(): int
    {
        return 14;
    }
}
