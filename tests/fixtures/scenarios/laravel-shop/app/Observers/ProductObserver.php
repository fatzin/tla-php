<?php

namespace App\Observers;

use App\Models\Product;
use TlaPhp\Php\Model;

class ProductObserver
{
    public function creating(Product $product): void
    {
        Model::record('observer', 'creating ' . $product->sku);
    }

    public function created(Product $product): void
    {
        Model::record('observer', 'created ' . $product->id);
    }
}
