<?php

namespace App\Probe\Jobs;

use App\Probe\H;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;

class TimedJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        Model::record('log', 'ran @' . H::at());
    }
}
