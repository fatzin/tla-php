<?php

namespace App\Probe\Jobs;

use App\Probe\H;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;


class ReleaseJob implements ShouldQueue
{
    use Queueable;

    public $tries = 3;

    public function handle(): void
    {
        Model::record("log", "attempt " . $this->attempts() . " @" . H::at());
        if ($this->attempts() === 1) {
            $this->release(7);
            return;
        }
        if ($this->attempts() === 2) {
            $this->release();
            return;
        }
        Model::record("log", "done");
    }

    public function failed(\Throwable $error): void
    {
        Model::record("log", "failed " . $error::class . " " . $error->getMessage() . " @" . H::at());
    }
}
