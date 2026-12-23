<?php

namespace App\Probe\Jobs;

use App\Probe\H;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;


class TriesZero implements ShouldQueue
{
    use Queueable;

    public $tries = 0;

    public $backoff = 1;

    public function handle(): void
    {
        Model::record("log", "attempt " . $this->attempts());
        if ($this->attempts() < 5) {
            throw new \RuntimeException("boom");
        }
    }
}
