<?php

declare(strict_types=1);

namespace TlaPhp\Error;

/** Base class of every error TLA-PHP throws. The exit code matches TLC's. */
abstract class TlaError extends \RuntimeException
{
    abstract public function getExitCode(): int;
}
