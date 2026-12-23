<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;

class BuildReport implements ShouldQueueAfterCommit, ShouldBeUnique
{
    use Queueable;

    public function __construct(public int $uniqueFor = 0, private int $takes = 0)
    {
    }

    public function handle(): void
    {
        Model::record('building', 1);
        sleep($this->takes);
        Model::record('built', 1);
    }
}
