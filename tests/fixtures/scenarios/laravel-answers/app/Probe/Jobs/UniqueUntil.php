<?php

namespace App\Probe\Jobs;

use App\Probe\H;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;

class UniqueUntil implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Queueable;

    public $tries = 3;

    public function middleware(): array
    {
        return [new DispatchesAgain()];
    }

    public function handle(): void
    {
        Model::record("log", "ran attempt " . $this->attempts());
    }
}
