<?php

namespace App\Probe\Jobs;

use App\Probe\H;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;


class ReleaseOnce implements ShouldQueue
{
    use Queueable;

    public $tries = 1;

    public function handle(): void
    {
        Model::record("log", "attempt " . $this->attempts() . " @" . H::at());
        $this->release(2);
        Model::record("log", "after release");
    }

    public function failed(\Throwable $error): void
    {
        Model::record("log", "failed " . $error::class . " " . $error->getMessage() . " @" . H::at());
    }
}
