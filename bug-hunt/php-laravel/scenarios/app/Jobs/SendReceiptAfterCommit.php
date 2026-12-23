<?php

namespace App\Jobs;

use App\Models\Invoice;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Model;

/** The same, and the job says itself that it waits for the commit. */
class SendReceiptAfterCommit implements ShouldQueueAfterCommit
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
