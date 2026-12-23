<?php

namespace Scenarios;

use Illuminate\Support\Facades\Storage;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;

/** BUG: append() looks, reads and writes: a line that another process wrote in between is lost. */
#[Scenario]
class AppendLosesALine
{
    public function setUp(): void
    {
        Storage::put('audit.log', 'start');
    }

    #[Process]
    public function first(): void
    {
        Storage::append('audit.log', 'first');
    }

    #[Process]
    public function second(): void
    {
        Storage::append('audit.log', 'second');
    }

    #[AtEnd]
    public function bothLinesAreThere(): bool
    {
        $text = Storage::get('audit.log');

        return str_contains($text, 'first') && str_contains($text, 'second');
    }
}

/** ok: each process writes a file of its own. */
#[Scenario]
class OneFileEach
{
    #[Process(times: 2)]
    public function export(): void
    {
        $name = 'export-' . \TlaPhp\token() . '.csv';
        Storage::put($name, 'rows');
    }

    #[AtEnd]
    public function bothFiles(): bool
    {
        return count(Storage::files()) === 2;
    }
}

/** BUG: a file is checked and then written: both processes find nothing and write, the second one wins. */
#[Scenario]
class CheckThenPut
{
    #[Process(times: 2)]
    public function claim(): void
    {
        if (!Storage::exists('lock.txt')) {
            Storage::put('lock.txt', \TlaPhp\token());
            \TlaPhp\Php\Model::record('claimed');
        }
    }

    #[AtEnd]
    public function oneClaim(): bool
    {
        return count(\TlaPhp\Php\Model::recorded('claimed')) === 1;
    }
}
