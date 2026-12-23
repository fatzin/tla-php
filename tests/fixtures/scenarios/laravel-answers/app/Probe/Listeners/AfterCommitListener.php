<?php

namespace App\Probe\Listeners;

use App\Probe\Events\Evt;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use TlaPhp\Php\Model;

class AfterCommitListener implements ShouldHandleEventsAfterCommit
{
    public function handle(Evt $event): void
    {
        Model::record('log', 'listener after commit: ' . $event->name);
    }
}
