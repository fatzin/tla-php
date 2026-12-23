<?php
namespace App\Actions;
use App\Events\OrderPlaced;
use App\Exceptions\SoldOut;
use App\Models\{Order, Product, User};
use Illuminate\Support\Facades\DB;
class PlaceOrder
{
    /** @param array<string, int> $items how many, by slug */
    public function __invoke(User $user, array $items): Order
    {
        return DB::transaction(function () use ($user, $items) {
            $products = Product::whereIn('slug', array_keys($items))->lockForUpdate()->get()->keyBy('slug');
            $order = $user->orders()->create(['total' => 0]);
            foreach ($items as $slug => $count) {
                $product = $products[$slug] ?? abort(404, "No {$slug}");
                throw_if($product->stock < $count, SoldOut::class);
                $product->decrement('stock', $count);
                $order->lines()->create(['product_id' => $product->id, 'count' => $count, 'price' => $product->price]);
            }
            $order->update(['total' => $order->lines->sum(fn ($line) => $line->price * $line->count)]);
            OrderPlaced::dispatch($order);
            return $order;
        });
    }
}
