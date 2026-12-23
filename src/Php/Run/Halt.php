<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** PHP would only warn here, and go on with a value nobody asked for. */
final class Halt extends \Exception
{
    public function __construct(public readonly string $reason, public readonly string $phpFile, public readonly int $phpLine)
    {
        parent::__construct("{$phpFile}:{$phpLine}: {$reason}");
    }
}
