<?php

declare(strict_types=1);

namespace TlaPhp\Php;

use TlaPhp\Error\TlaError;

/** PHP code that does not parse (exit code 150), that PHP or its framework refuses (14), or that has no exact translation (255). */
final class PhpSourceError extends TlaError
{
    public function __construct(
        public readonly string $reason,
        public readonly string $phpFile,
        public readonly int $phpLine,
        private readonly int $exitCode = 255,
        /** The class of a framework whose stand-in in `stubs/` lacks what the code needs. */
        public readonly ?string $standIn = null,
    ) {
        $here = getcwd() . '/';
        $file = str_starts_with($phpFile, $here) ? substr($phpFile, strlen($here)) : $phpFile;
        parent::__construct("{$file}:{$phpLine}: {$reason}");
    }

    public function getExitCode(): int
    {
        return $this->exitCode;
    }
}
