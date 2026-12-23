<?php

namespace App\Probe\Jobs;

use App\Probe\H;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;
use Illuminate\Queue\Middleware\WithoutOverlapping;

class OverlapA implements ShouldQueue
{
    use Queueable;

    public $tries = 1;

    public function __construct(public bool $shared = true)
    {
    }

    public function middleware(): array
    {
        $middleware = new WithoutOverlapping("k");

        return [$this->shared ? $middleware->shared() : $middleware];
    }

    public function handle(): void
    {
        Model::record("log", "A runs");
        $other = new OverlapB();
        $middleware = new WithoutOverlapping("k");
        if ($this->shared) {
            $middleware = $middleware->shared();
        }
        $middleware->handle($other, function () {
            Model::record("log", "B ran inside A");
        });
        Model::record("log", "A ends");
    }
}
