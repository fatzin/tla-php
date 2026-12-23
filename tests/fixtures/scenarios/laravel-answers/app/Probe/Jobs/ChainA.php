<?php

namespace App\Probe\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;

class ChainA implements ShouldQueue
{
    use Queueable;

    public $tries = 2;

    public function __construct(public string $name = 'A', public string $mode = 'ok')
    {
    }

    public function handle(): void
    {
        Model::record('log', $this->name . ' attempt ' . $this->attempts());
        if ($this->mode === 'fail') {
            throw new \RuntimeException('chain ' . $this->name . ' fails');
        }
        if ($this->mode === 'release' && $this->attempts() === 1) {
            $this->release(4);
        }
    }

    public function failed(\Throwable $error): void
    {
        Model::record('log', $this->name . ' failed');
    }
}
