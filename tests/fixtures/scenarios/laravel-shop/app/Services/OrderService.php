<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class OrderService
{
    /** Reads the stock, checks it, then writes it back: two buyers can both pass. */
    public function placeUnsafe(User $user, Product $product, int $quantity): ?Order
    {
        $product = Product::findOrFail($product->id);
        if ($product->stock < $quantity) {
            return null;
        }

        return DB::transaction(function () use ($user, $product, $quantity) {
            $product->update(['stock' => $product->stock - $quantity]);
            $order = Order::create(['user_id' => $user->id, 'total_cents' => (int) ($product->price * 100) * $quantity]);
            OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'quantity' => $quantity, 'price_cents' => (int) ($product->price * 100)]);

            return $order;
        });
    }

    /** The stock is locked while it is checked. */
    public function place(User $user, Product $product, int $quantity): ?Order
    {
        return DB::transaction(function () use ($user, $product, $quantity) {
            $locked = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            if ($locked->stock < $quantity) {
                return null;
            }
            $locked->decrement('stock', $quantity);
            $order = $user->orders()->create(['total_cents' => (int) ($locked->price * 100) * $quantity]);
            $order->items()->create(['product_id' => $locked->id, 'quantity' => $quantity, 'price_cents' => (int) ($locked->price * 100)]);

            return $order;
        });
    }
}
