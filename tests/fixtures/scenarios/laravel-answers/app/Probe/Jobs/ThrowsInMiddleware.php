<?php

namespace App\Probe\Jobs;

use App\Probe\H;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;


class ThrowsInMiddleware implements ShouldQueue
{
    use Queueable;

    public $tries = 2;

    public function middleware(): array
    {
        return [new FailsOnce()];
    }

    public function handle(): void
    {
        Model::record("log", "handle");
    }

    public function failed(\Throwable $error): void
    {
        Model::record("log", "failed");
    }
}
