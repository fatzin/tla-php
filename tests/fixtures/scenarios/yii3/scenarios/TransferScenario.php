<?php

declare(strict_types=1);

namespace Scenarios;

use App\Ledger\Account;
use App\Ledger\Entry;
use App\Ledger\TransferService;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** Two transfers in opposite directions. */
#[Scenario]
class TransferScenario
{
    protected const METHOD = 'transfer';

    public function setUp(): void
    {
        foreach (['ana', 'bob'] as $owner) {
            $account = new Account();
            $account->owner = $owner;
            $account->deposit(100);
            $account->save();
        }
    }

    #[Process]
    public function anaToBob(TransferService $transfers): void
    {
        $transfers->{static::METHOD}(1, 2, 30);
        Model::record('done');
    }

    #[Process]
    public function bobToAna(TransferService $transfers): void
    {
        $transfers->{static::METHOD}(2, 1, 10);
        Model::record('done');
    }

    #[Invariant]
    public function everyBalanceIsTheSumOfItsEntries(): bool
    {
        foreach (Account::query()->with('entries')->all() as $account) {
            if ($account->getBalance() !== 100 + array_sum(array_map(fn (Entry $entry) => $entry->amount, $account->getEntries()))) {
                return false;
            }
        }

        return true;
    }
}

#[Scenario]
class TransferLockedScenario extends TransferScenario
{
    protected const METHOD = 'transferLocked';

    #[AtEnd]
    public function bothAreDone(): bool
    {
        return count(Model::recorded('done')) === 2;
    }
}

#[Scenario]
class TransferInOrderScenario extends TransferScenario
{
    protected const METHOD = 'transferInOrder';

    #[AtEnd]
    public function bothAreDone(): bool
    {
        return count(Model::recorded('done')) === 2;
    }
}
