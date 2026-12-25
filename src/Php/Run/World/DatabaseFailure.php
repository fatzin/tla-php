<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/** An error the database answers with, for the program to catch. */
final class DatabaseFailure extends \Exception
{
    /** @param string $kind unique, deadlock, lock, range, null, column, table, foreign, aborted, savepoint, transaction or syntax */
    public function __construct(public readonly string $kind, string $message, public readonly string $sqlState)
    {
        parent::__construct($message);
    }
}
