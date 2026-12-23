<?php
namespace App\Jobs;
use App\Mail\Receipt;
use App\Models\Order;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;
class SendReceipt implements ShouldQueue
{
    use Queueable;
    public int $tries = 2;
    public function __construct(public Order $order) {}
    public function handle(): void { Mail::to($this->order->user)->send(new Receipt($this->order)); $this->order->increment('receipts'); }
}
