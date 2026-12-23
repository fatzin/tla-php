<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use TlaPhp\Php\Model;

class SyncCatalog implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 2;

    public function __construct(private string $shop)
    {
    }

    public function uniqueId(): string
    {
        return $this->shop;
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->shop))->releaseAfter(5)];
    }

    public function handle(): void
    {
        Model::record('synced', [$this->shop, $this->attempts()]);
        if ($this->attempts() === 1) {
            $this->release(3);
            return;
        }
        if ($this->shop === 'bad') {
            throw new \RuntimeException('catalog is broken');
        }
    }

    public function failed(\Throwable $error): void
    {
        Model::record('failures', $error->getMessage());
    }
}
