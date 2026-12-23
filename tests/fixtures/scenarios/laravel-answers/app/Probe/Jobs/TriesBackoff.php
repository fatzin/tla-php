<?php

namespace App\Probe\Jobs;

use App\Probe\H;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;


class TriesBackoff implements ShouldQueue
{
    use Queueable;

    public $tries = 3;

    public $backoff = 10;

    public function handle(): void
    {
        Model::record("log", "attempt " . $this->attempts() . " @" . H::at());
        throw new \RuntimeException("boom " . $this->attempts());
    }

    public function failed(\Throwable $error): void
    {
        Model::record("log", "failed " . $error::class . " " . $error->getMessage() . " @" . H::at());
    }
}
