<?php

namespace App\Probe\Jobs;

use App\Probe\H;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;


class AfterCommitProp implements ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->afterCommit = true;
    }

    public function handle(): void
    {
        Model::record("log", "ran");
    }
}
