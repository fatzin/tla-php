<?php

declare(strict_types=1);

namespace TlaPhp\Check;

/** The outcome of a run, with the numbers TLC reports. */
final readonly class CheckResult
{
    public function __construct(
        public int $exitCode,
        public int $generated,
        public int $distinct,
        public int $left,
        public int $depth,
    ) {
    }
}
