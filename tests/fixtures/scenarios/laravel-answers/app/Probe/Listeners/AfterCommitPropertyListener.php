<?php

namespace App\Probe\Listeners;

use App\Probe\Events\Evt;
use TlaPhp\Php\Model;

class AfterCommitPropertyListener
{
    public $afterCommit = true;

    public function handle(Evt $event): void
    {
        Model::record('log', 'property listener after commit: ' . $event->name);
    }
}
