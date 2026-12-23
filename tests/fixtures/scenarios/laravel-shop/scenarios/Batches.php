<?php

namespace Scenarios;

use App\Models\Product;
use App\Services\Importer;
use Illuminate\Support\Facades\Bus;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** ok: a batch of three rows, two workers; then() and finally() run once. */
#[Scenario(workers: 2)]
class ImportBatch
{
    #[Process]
    public function upload(Importer $importer): void
    {
        $importer->import(['A-1', 'A-2', 'A-3']);
    }

    #[AtEnd]
    public function everyRowIsInAndThenRanOnce(): bool
    {
        return Product::count() === 3 && Model::recorded('then') === ['import'] && count(Model::recorded('finally')) === 1;
    }
}

/** ok: a failing row cancels the rest; catch() runs once and finally() too. */
#[Scenario(workers: 2)]
class ImportBatchFails
{
    #[Process]
    public function upload(Importer $importer): void
    {
        $importer->import(['B-1', 'B-2', 'B-3'], ['B-2']);
    }

    #[AtEnd]
    public function catchRanOnceAndNoThen(): bool
    {
        return count(Model::recorded('catch')) === 1 && Model::recorded('then') === [] && count(Model::recorded('finally')) === 1;
    }
}
