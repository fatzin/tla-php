<?php

namespace App\Probe\Observers;

use App\Probe\Models\Observed;
use TlaPhp\Php\Model;

class AfterCommitProperty
{
    public $afterCommit = true;

    public function created(Observed $item): void
    {
        Model::record('ev', 'property observer: created ' . $item->name);
    }
}
