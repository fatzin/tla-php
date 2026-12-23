<?php

namespace App\Probe\Jobs;

use App\Probe\H;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;


class BackoffList implements ShouldQueue
{
    use Queueable;

    public $tries = 4;

    public $backoff = [5, 20];

    public function handle(): void
    {
        Model::record("log", "attempt " . $this->attempts() . " @" . H::at());
        throw new \RuntimeException("boom");
    }
}
