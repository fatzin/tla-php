<?php

namespace App\Jobs;

use App\Models\Invoice;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;

/** Writes down which status the invoice had when the receipt went out. */
class SendReceipt implements ShouldQueue
{
    use Queueable;

    public function __construct(public Invoice $invoice)
    {
    }

    public function handle(): void
    {
        Model::record('receipt', [$this->invoice->id, $this->invoice->fresh()->status]);
    }
}
