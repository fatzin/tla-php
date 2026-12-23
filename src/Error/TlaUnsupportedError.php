<?php

declare(strict_types=1);

namespace TlaPhp\Error;

use TlaPhp\Syntax\Span;

/** A TLA+ feature TLA-PHP does not implement yet. */
final class TlaUnsupportedError extends TlaError
{
    public function __construct(string $message, public readonly ?Span $span = null)
    {
        parent::__construct($span === null ? $message : "{$span}: {$message}");
    }

    public function getExitCode(): int
    {
        return 255;
    }
}
