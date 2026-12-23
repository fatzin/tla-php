<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use TlaPhp\Php\Model;

/** One import per user at a time, as the documentation shows, without an expiry. */
class ImportFile implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public function middleware(): array
    {
        return [new WithoutOverlapping('user-1')];
    }

    public function handle(): void
    {
        Model::step('reads the file');
        Model::record('imported', 1);
    }

    public function failed(\Throwable $error): void
    {
        Model::record('failed', get_class($error));
    }
}
