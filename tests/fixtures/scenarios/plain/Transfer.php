<?php

declare(strict_types=1);

namespace Plain;

use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** Two withdrawals of a bank account through PDO. */
final class Accounts
{
    public function __construct(private readonly \PDO $pdo) {}

    public function withdraw(int $id, int $amount): bool
    {
        $this->pdo->beginTransaction();
        $read = $this->pdo->prepare('SELECT balance FROM accounts WHERE id = ?');
        $read->execute([$id]);
        $balance = $read->fetchColumn();
        if ($balance < $amount) {
            $this->pdo->rollBack();
            return false;
        }
        $this->pdo->prepare('UPDATE accounts SET balance = :balance WHERE id = :id')->execute(['balance' => $balance - $amount, 'id' => $id]);
        $this->pdo->commit();
        Model::record('cash', $amount);
        return true;
    }
}

#[Scenario]
final class Transfer
{
    public function setUp(): void
    {
        Model::table('accounts', ['balance' => 'int']);
        Model::insert('accounts', ['balance' => 100]);
    }

    #[Process(times: 2)]
    public function withdraw(Accounts $accounts): void
    {
        $accounts->withdraw(1, 60);
    }

    #[Invariant]
    public function noMoneyAppears(): bool
    {
        return Model::rows('accounts')[0]['balance'] + array_sum(Model::recorded('cash')) <= 100;
    }
}
