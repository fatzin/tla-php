<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** Everything a program shares with others: the database, queues, caches, the clock. */
interface Bridge
{
    /**
     * @param list<mixed> $arguments
     * @return mixed plain values only: no objects
     */
    public function call(string $operation, array $arguments, Interpreter $interpreter): mixed;
}
