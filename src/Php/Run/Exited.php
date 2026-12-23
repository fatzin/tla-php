<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** `exit`. */
final class Exited extends \Exception
{
    /**
     * @param int $status what the process ends with
     * @param bool $isFatal whether an error that PHP cannot go on after ended it
     */
    public function __construct(public readonly int $status = 0, public readonly bool $isFatal = false)
    {
        parent::__construct();
    }
}
