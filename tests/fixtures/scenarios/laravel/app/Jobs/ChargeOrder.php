<?php

namespace App\Jobs;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;

/** Charges the card, then writes that it did. */
class ChargeOrder implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 10;

    public function __construct(public Order $order, public bool $withKey = false)
    {
    }

    public function handle(): void
    {
        if ($this->order->status === OrderStatus::Paid) {
            return;
        }

        Http::baseUrl('https://pay.example.com')
            ->withToken(config('services.pay.token'))
            ->post('/charges', [
                'amount' => $this->order->quantity * $this->order->product->price,
                'key' => $this->withKey ? "order-{$this->order->id}" : null,
            ])
            ->throw();

        $this->order->update(['status' => OrderStatus::Paid, 'paid_at' => now()]);
    }
}
