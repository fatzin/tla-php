<?php

namespace App\Probe\Jobs;

use App\Probe\H;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;
use Illuminate\Contracts\Queue\ShouldBeUnique;

class UniqueFor implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public $tries = 1;

    public $uniqueFor = 30;

    public function handle(): void
    {
        Model::record("log", "ran");
    }
}
