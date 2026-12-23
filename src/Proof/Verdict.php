<?php

declare(strict_types=1);

namespace TlaPhp\Proof;

enum Verdict: string
{
    case Proved = 'proved';
    /** By the solver that the user gave, not by TLA-PHP. */
    case Solved = 'proved by the external solver';
    /** Every way was tried. That does not make it false. */
    case Unproved = 'not proved';
    case Timeout = 'not proved in time';
    case Omitted = 'omitted';
    /** No proof, or one with something that is not supported. */
    case Unchecked = 'not checked';
}
