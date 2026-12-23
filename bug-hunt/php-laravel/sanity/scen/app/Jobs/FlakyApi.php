<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\ThrottlesExceptions;
use TlaPhp\Php\Model;

class FlakyApi implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function middleware(): array
    {
        return [new ThrottlesExceptions(2, 10)];
    }

    public function handle(): void
    {
        Model::record('calls', 1);
        throw new \RuntimeException('the API is down');
    }
}
