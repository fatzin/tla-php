<?php

namespace App\Jobs;

use App\Models\{Payment, Wallet};
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/** Credits 10 for the payment webhook 'p1'. */
class CreditWallet implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** 0: add and be done; 1: create the payment first and credit when it is new; 2: the same in one transaction */
    public function __construct(private int $how)
    {
    }

    public function handle(): void
    {
        match ($this->how) {
            0 => Wallet::whereKey(1)->increment('balance', 10),
            1 => $this->once(),
            2 => DB::transaction(fn () => $this->once()),
        };
    }

    private function once(): void
    {
        $payment = Payment::firstOrCreate(['ref' => 'p1']);
        if ($payment->wasRecentlyCreated) {
            Wallet::whereKey(1)->increment('balance', 10);
        }
    }
}
