<?php

declare(strict_types=1);

namespace TlaPhp\Proof\Prover;

/** The facts of a branch contradict each other. */
final class Conflict extends \Exception
{
    /** @param int $dependencies a bit for each case split that the contradiction uses */
    public function __construct(public readonly int $dependencies)
    {
        parent::__construct();
    }
}
