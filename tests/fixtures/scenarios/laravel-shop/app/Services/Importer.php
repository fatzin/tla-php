<?php

namespace App\Services;

use App\Jobs\ImportRow;
use App\Models\Product;
use Illuminate\Bus\Batch;
use Illuminate\Support\Facades\Bus;
use TlaPhp\Php\Model;

class Importer
{
    public function import(array $skus, array $failing = []): Batch
    {
        return Bus::batch(array_map(fn (string $sku) => new ImportRow($sku, in_array($sku, $failing, true)), $skus))
            ->name('import')
            ->then(function (Batch $batch) {
                Model::record('then', $batch->name);
            })
            ->catch(function (Batch $batch, \Throwable $e) {
                Model::record('catch', $e->getMessage());
            })
            ->finally(function (Batch $batch) {
                Model::record('finally', [$batch->totalJobs, $batch->failedJobs]);
            })
            ->dispatch();
    }
}
