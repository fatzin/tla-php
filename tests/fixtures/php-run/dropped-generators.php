<?php

declare(strict_types=1);

namespace DroppedGenerators;

/** What a generator still runs when nothing refers to it any more, and before what goes on after it. */

final class Lock
{
    public function __construct(private string $name) { echo "take {$name}\n"; }

    public function __destruct() { echo "free {$this->name}\n"; }
}

function rows(string $name): \Generator
{
    $lock = new Lock($name);
    try {
        yield 1;
        yield 2;
    } catch (\Throwable) {
        echo "never\n";
    } finally {
        echo "finally {$name}\n";
    }
    echo "end of {$name}\n";
}

function outer(): \Generator
{
    try {
        yield from rows('inner');
    } finally {
        echo "finally outer\n";
    }
}

function first(\Generator $rows): int
{
    foreach ($rows as $row) {
        return $row;
    }
    return 0;
}

function main(): void
{
    $rows = rows('assigned');
    $rows->current();
    $rows = null;
    echo "after assigned\n";

    echo first(rows('returned')), "\n";

    foreach (rows('broken') as $row) {
        break;
    }
    echo "after broken\n";

    echo first(outer()), "\n";

    $rows = rows('whole');
    foreach ($rows as $row) {
        echo $row, "\n";
    }
    unset($rows);
    echo "after whole\n";

    $rows = rows('never started');
    unset($rows);
    echo "after never started\n";

    $inFunction = function (): void {
        $rows = rows('local');
        $rows->next();
        echo "leaves\n";
    };
    $inFunction();
    echo "after local\n";
}
