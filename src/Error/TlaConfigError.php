<?php

declare(strict_types=1);

namespace TlaPhp\Error;

use TlaPhp\Syntax\Span;

/** A model configuration (.cfg) that does not parse or cannot be read. TLC exits with 151. */
final class TlaConfigError extends TlaError
{
    public function __construct(string $message, public readonly ?Span $span = null)
    {
        parent::__construct($span === null ? $message : "{$span}: {$message}");
    }

    public function getExitCode(): int
    {
        return 151;
    }
}
