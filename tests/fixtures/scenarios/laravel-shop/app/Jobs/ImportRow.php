<?php

namespace App\Jobs;

use App\Models\Product;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;

class ImportRow implements ShouldQueue
{
    use Batchable, Queueable;

    public function __construct(public string $sku, public bool $fails = false)
    {
    }

    public function handle(): void
    {
        if ($this->batch()?->cancelled()) {
            Model::record('skipped', $this->sku);

            return;
        }
        if ($this->fails) {
            throw new \RuntimeException("bad row {$this->sku}");
        }
        Product::create(['sku' => $this->sku, 'name' => $this->sku, 'price' => 1, 'stock' => 1]);
        Model::record('imported', $this->sku);
    }
}
