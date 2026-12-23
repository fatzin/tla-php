<?php

namespace App\Probe\Jobs;

use App\Probe\H;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;


class FailsManually implements ShouldQueue
{
    use Queueable;

    public $tries = 3;

    public function __construct(public string $mode = "exception")
    {
    }

    public function handle(): void
    {
        Model::record("log", "before");
        if ($this->mode === "exception") {
            $this->fail(new \RuntimeException("manual"));
        } elseif ($this->mode === "string") {
            $this->fail("text");
        } else {
            $this->fail();
        }
        Model::record("log", "after");
    }

    public function failed(\Throwable $error): void
    {
        Model::record("log", "failed " . $error::class . " " . $error->getMessage());
    }
}
