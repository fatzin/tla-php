<?php

namespace App\Probe\Jobs;

use App\Probe\H;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;


class ModelJob implements ShouldQueue
{
    use Queueable;

    public $tries = 3;

    public function __construct(public \App\Probe\Models\Item $item)
    {
    }

    public function handle(): void
    {
        Model::record("log", "ran for " . $this->item->name . " qty " . $this->item->qty);
    }

    public function failed(\Throwable $error): void
    {
        Model::record("log", "failed " . $error::class);
    }
}
