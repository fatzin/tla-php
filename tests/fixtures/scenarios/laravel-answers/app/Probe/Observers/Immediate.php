<?php

namespace App\Probe\Observers;

use App\Probe\Models\Observed;
use TlaPhp\Php\Model;

class Immediate
{
    public function created(Observed $item): void
    {
        Model::record('ev', 'immediate observer: created ' . $item->name);
    }

    public function saved(Observed $item): void
    {
        Model::record('ev', 'immediate observer: saved ' . $item->name);
    }
}
