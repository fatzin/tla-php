<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use Illuminate\Support\Facades\DB;

class OutOfStock extends \RuntimeException
{
}

class OrderService
{
    /** Checks the stock it read before, inside a transaction but without a lock. */
    public function place(int $productId, int $quantity): Order
    {
        return DB::transaction(function () use ($productId, $quantity) {
            $product = Product::findOrFail($productId);

            if ($product->stock < $quantity) {
                throw new OutOfStock("Only {$product->stock} left");
            }

            $product->decrement('stock', $quantity);

            return $product->orders()->create(['quantity' => $quantity]);
        });
    }

    /** The same with the row locked from the check to the commit. */
    public function placeLocked(int $productId, int $quantity): Order
    {
        return DB::transaction(function () use ($productId, $quantity) {
            $product = Product::lockForUpdate()->findOrFail($productId);

            if ($product->stock < $quantity) {
                throw new OutOfStock("Only {$product->stock} left");
            }

            $product->decrement('stock', $quantity);

            return $product->orders()->create(['quantity' => $quantity]);
        });
    }
}
