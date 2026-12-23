<?php

namespace App\Notifications;

use App\Channels\TapChannel;
use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use TlaPhp\Php\Model;

class OrderShipped extends Notification implements ShouldQueue
{
    use Queueable;

    public $tries = 2;

    public function __construct(public Order $order, public array $channels = [TapChannel::class, 'database'])
    {
    }

    public function via(object $notifiable): array
    {
        return $this->channels;
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $channel !== 'skipped';
    }

    public function toTap(object $notifiable): array
    {
        return ['order' => $this->order->id];
    }

    public function toArray(object $notifiable): array
    {
        return ['order_id' => $this->order->id, 'total' => $this->order->total_cents];
    }
}
