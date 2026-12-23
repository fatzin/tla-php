<?php

declare(strict_types=1);

namespace TlaPhp\Proof\Prover;

/** The search ended without a contradiction: nothing more to try, or no time left. */
final class Unproved extends \Exception
{
    public function __construct(public readonly bool $isTimeout)
    {
        parent::__construct();
    }
}
