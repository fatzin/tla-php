<?php

namespace App\Probe\Jobs;

use App\Probe\H;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;


class ModelJobDeleteMissing implements ShouldQueue
{
    use Queueable;

    public $tries = 3;

    public $deleteWhenMissingModels = true;

    public function __construct(public \App\Probe\Models\Item $item)
    {
    }

    public function handle(): void
    {
        Model::record("log", "ran");
    }

    public function failed(\Throwable $error): void
    {
        Model::record("log", "failed " . $error::class);
    }
}
