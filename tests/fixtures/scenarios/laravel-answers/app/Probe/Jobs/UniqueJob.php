<?php

namespace App\Probe\Jobs;

use App\Probe\H;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;
use Illuminate\Contracts\Queue\ShouldBeUnique;

class UniqueJob implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public $tries = 1;

    public function __construct(public string $mode = "ok")
    {
    }

    public function uniqueId(): string
    {
        return "x";
    }

    public function handle(): void
    {
        Model::record("log", "ran " . $this->mode);
        if ($this->mode === "fail") {
            throw new \RuntimeException("boom");
        }
    }

    public function failed(\Throwable $error): void
    {
        UniqueJob::dispatch("again");
        Model::record("log", "failed(); waiting after dispatching again: " . count(Model::waiting()));
    }
}
