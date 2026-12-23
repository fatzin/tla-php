<?php

namespace App\Probe\Jobs;

use App\Probe\H;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;


class SyncFail implements ShouldQueue
{
    use Queueable;

    public $tries = 3;

    public function handle(): void
    {
        Model::record("log", "attempt " . $this->attempts());
        throw new \RuntimeException("boom");
    }

    public function failed(\Throwable $error): void
    {
        Model::record("log", "failed " . $error->getMessage());
    }
}
