<?php

namespace App\Jobs;

use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\SkipIfBatchCancelled;
use TlaPhp\Php\Model;

/** A step of a batch or of a chain, whose mode says what it does. */
class Step implements ShouldQueue
{
    use Batchable, Queueable;

    public function __construct(public string $name, public string $mode = 'ok')
    {
    }

    public function middleware(): array
    {
        return $this->mode === 'skippable' ? [new SkipIfBatchCancelled()] : [];
    }

    public function handle(): void
    {
        $batch = $this->batch();
        Model::record('ran', $this->name);
        match ($this->mode) {
            'fail' => throw new \RuntimeException("{$this->name} failed"),
            'cancel' => $batch?->cancel(),
            'add' => $batch?->add([new Step("{$this->name}+", 'ok')]),
            'sees' => Model::record('sees', [$batch?->totalJobs, $batch?->pendingJobs, $batch?->cancelled(), $this->batching()]),
            default => null,
        };
    }

    public function failed(\Throwable $e): void
    {
        Model::record('failed', $this->name);
    }
}
