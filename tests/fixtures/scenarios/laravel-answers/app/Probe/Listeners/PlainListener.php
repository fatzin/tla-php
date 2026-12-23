<?php

namespace App\Probe\Listeners;

use App\Probe\Events\Evt;
use TlaPhp\Php\Model;

class PlainListener
{
    public function handle(Evt $event): mixed
    {
        Model::record('log', 'plain ' . $event->name);

        return 'plain-result';
    }
}
