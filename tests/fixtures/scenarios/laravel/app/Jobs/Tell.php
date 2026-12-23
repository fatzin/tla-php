<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;

class Tell implements ShouldQueue
{
    use Queueable;

    public function __construct(private string $what)
    {
        $this->afterCommit();
    }

    public function handle(): void
    {
        Model::record('told', $this->what);
    }
}
