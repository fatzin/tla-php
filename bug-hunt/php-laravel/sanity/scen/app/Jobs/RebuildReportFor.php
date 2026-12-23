<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;

/** The same, with the lock expiring after a minute, as the documentation advises. */
class RebuildReportFor implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $uniqueFor = 60;

    public function uniqueId(): string
    {
        return 'monthly';
    }

    public function handle(): void
    {
        Model::record('built', 1);
    }
}
