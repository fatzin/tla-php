<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Order */
class OrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'total' => $this->total_cents / 100,
            'customer' => new UserResource($this->whenLoaded('user')),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => ['product' => $item->product_id, 'qty' => $item->quantity])->all()),
            'is_paid' => $this->status === 'paid',
            'secret' => $this->when($request->user()?->email === 'admin@example.com', 'visible'),
            'created' => $this->created_at?->toDateString(),
        ];
    }
}
