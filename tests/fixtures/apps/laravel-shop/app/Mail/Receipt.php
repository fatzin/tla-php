<?php
namespace App\Mail;
use App\Models\Order;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\{Content, Envelope};
class Receipt extends Mailable
{
    public function __construct(public Order $order) {}
    public function envelope(): Envelope { return new Envelope(subject: "Receipt {$this->order->id}"); }
    public function content(): Content { return new Content(view: 'receipt', text: 'receipt-text'); }
}
