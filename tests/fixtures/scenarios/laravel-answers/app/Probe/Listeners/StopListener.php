<?php

namespace App\Probe\Listeners;

use App\Probe\Events\Evt;
use TlaPhp\Php\Model;

class StopListener
{
    public function handle(Evt $event): bool
    {
        Model::record('log', 'stop');

        return false;
    }
}
