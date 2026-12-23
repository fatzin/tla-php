<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;

class StepJob implements ShouldQueue
{
    use Queueable;

    public function __construct(private string $name)
    {
    }

    public function handle(): void
    {
        Model::record('ran', $this->name);
    }
}
