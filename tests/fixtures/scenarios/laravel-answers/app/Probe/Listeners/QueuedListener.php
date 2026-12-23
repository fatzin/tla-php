<?php

namespace App\Probe\Listeners;

use App\Probe\Events\Evt;
use App\Probe\H;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use TlaPhp\Php\Model;

class QueuedListener implements ShouldQueue
{
    use InteractsWithQueue;

    public $tries = 3;

    public $backoff = 5;

    public function handle(Evt $event): void
    {
        Model::record('log', 'listener ' . $event->name . ' attempt ' . $this->attempts() . ' @' . H::at());
        if ($this->attempts() < 3) {
            throw new \RuntimeException('not yet');
        }
    }

    public function failed(Evt $event, \Throwable $error): void
    {
        Model::record('log', 'listener failed ' . $error->getMessage());
    }
}
