<?php
namespace App\Notifications;
use App\Models\Order;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
class NewOrder extends Notification
{
    public function __construct(private Order $order) {}
    public function via(object $notifiable): array { return ['mail', 'database']; }
    public function toMail(object $notifiable): MailMessage { return (new MailMessage())->subject("Order {$this->order->id}")->line('There is a new order.')->action('See it', url("/orders/{$this->order->id}")); }
    public function toArray(object $notifiable): array { return ['order' => $this->order->id]; }
}
