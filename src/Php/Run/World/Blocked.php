<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/** A statement has to wait for the transactions of other processes. */
final class Blocked extends \Exception
{
    /**
     * @param array<int, true> $by
     * @param array<string, mixed>|null $state what the database, or then the world, is while it waits, when that is not what it was before:
     *     PostgreSQL keeps what the statement saw when it began, and the locks it has already
     */
    public function __construct(public readonly array $by, public readonly string $on, public readonly ?array $state = null)
    {
        parent::__construct($on);
    }
}
