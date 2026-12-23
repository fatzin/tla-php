<?php

declare(strict_types=1);

namespace App\Ledger;

use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class TransferService
{
    public function __construct(private ConnectionInterface $db)
    {
    }

    /** Both balances are written from what was read before. */
    public function transfer(int $from, int $to, int $amount): void
    {
        $this->db->transaction(function () use ($from, $to, $amount): void {
            $this->move(Account::query()->findByPk($from), Account::query()->findByPk($to), $amount);
        });
    }

    /** Locks each account when it needs it: two transfers in opposite directions wait for each other. */
    public function transferLocked(int $from, int $to, int $amount): void
    {
        $this->db->transaction(function () use ($from, $to, $amount): void {
            $this->move($this->lock($from), $this->lock($to), $amount);
        });
    }

    /** Locks them in the same order always. */
    public function transferInOrder(int $from, int $to, int $amount): void
    {
        $this->db->transaction(function () use ($from, $to, $amount): void {
            $accounts = Account::query()->where(['id' => [$from, $to]])->orderBy('id')->for('UPDATE')->indexBy('id')->all();
            $this->move($accounts[$from], $accounts[$to], $amount);
        });
    }

    private function lock(int $id): Account
    {
        return Account::query()->where(['id' => $id])->for('UPDATE')->one();
    }

    private function move(Account $from, Account $to, int $amount): void
    {
        $from->withdraw($amount);
        $to->deposit($amount);
        $from->save();
        $to->save();
        foreach ([[$from, -$amount], [$to, $amount]] as [$account, $change]) {
            $entry = new Entry();
            $entry->account_id = $account->id;
            $entry->amount = $change;
            $entry->save();
        }
    }
}
