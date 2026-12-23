<?php

namespace App\Probe\Observers;

use App\Probe\Models\Observed;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use TlaPhp\Php\Model;

class AfterCommitInterface implements ShouldHandleEventsAfterCommit
{
    public function created(Observed $item): void
    {
        Model::record('ev', 'interface observer: created ' . $item->name);
    }
}
