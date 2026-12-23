<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;

class RebuildReportAfterCommit implements ShouldQueueAfterCommit, ShouldBeUnique
{
    use Queueable;

    public function uniqueId(): string
    {
        return 'monthly';
    }

    public function handle(): void
    {
        Model::record('built', 1);
    }
}
