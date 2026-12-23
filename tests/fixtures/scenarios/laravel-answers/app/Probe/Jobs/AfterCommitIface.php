<?php

namespace App\Probe\Jobs;

use App\Probe\H;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

class AfterCommitIface implements ShouldQueue, ShouldQueueAfterCommit
{
    use Queueable;

    public function handle(): void
    {
        Model::record("log", "ran");
    }
}
