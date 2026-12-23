<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** Ends the body of a generator that the program dropped: only its `finally` blocks still run. */
final class Closing extends \Exception
{
    /** Whether a `finally` ran on the way. From there on PHP takes up again the exceptions that waited for one to end. */
    public bool $hasRun = false;
}
