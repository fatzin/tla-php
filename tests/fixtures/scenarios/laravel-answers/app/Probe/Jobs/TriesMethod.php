<?php

namespace App\Probe\Jobs;

use App\Probe\H;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;


class TriesMethod implements ShouldQueue
{
    use Queueable;

    public function tries(): int
    {
        return 3;
    }

    public function handle(): void
    {
        Model::record("log", "attempt " . $this->attempts());
        throw new \RuntimeException("boom");
    }
}
