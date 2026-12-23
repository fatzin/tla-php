<?php

namespace App\Probe\Jobs;

use App\Probe\H;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;


class MiddlewareJob implements ShouldQueue
{
    use Queueable;

    public $tries = 2;

    public function middleware(): array
    {
        return [new Around("outer"), new Around("inner")];
    }

    public function handle(): void
    {
        Model::record("log", "handle");
    }
}
