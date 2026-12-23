<?php

declare(strict_types=1);

namespace TlaPhp\Error;

use TlaPhp\Syntax\Span;

/** A module that does not parse. TLC exits with 150. */
final class TlaSyntaxError extends TlaError
{
    public function __construct(string $message, public readonly ?Span $span = null)
    {
        parent::__construct($span === null ? $message : "{$span}: {$message}");
    }

    public function getExitCode(): int
    {
        return 150;
    }
}
