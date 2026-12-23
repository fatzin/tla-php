<?php

declare(strict_types=1);

namespace Numbers;

use BcMath\Number;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** Interest on an account whose money is counted with BcMath\Number, so that no cent is lost to a float. */
class Interest
{
    public function __construct(protected readonly \PDO $pdo) {}

    public function pay(int $id, Number $rate): void
    {
        $this->pdo->beginTransaction();
        $balance = $this->read($id);
        $paid = ($balance * $rate)->round(2);
        $this->pdo->prepare('UPDATE accounts SET balance = ? WHERE id = ?')->execute([$balance + $paid, $id]);
        $this->pdo->commit();
        Model::record('paid', $paid);
    }

    protected function read(int $id): Number
    {
        $read = $this->pdo->prepare('SELECT balance FROM accounts WHERE id = ?');
        $read->execute([$id]);
        return new Number($read->fetchColumn());
    }
}

final class LockedInterest extends Interest
{
    protected function read(int $id): Number
    {
        $read = $this->pdo->prepare('SELECT balance FROM accounts WHERE id = ? FOR UPDATE');
        $read->execute([$id]);
        return new Number($read->fetchColumn());
    }
}

/** The sums are exact, and money is lost all the same: both read the balance before either writes it. */
#[Scenario(database: 'mysql')]
class LostInterest
{
    public function setUp(): void
    {
        Model::table('accounts', ['balance' => 'decimal(12, 2)']);
        Model::insert('accounts', ['balance' => '19.99']);
    }

    #[Process]
    public function monthly(Interest $interest): void
    {
        $interest->pay(1, new Number('0.015'));
    }

    #[Process]
    public function bonus(Interest $interest): void
    {
        $interest->pay(1, new Number('0.1'));
    }

    #[AtEnd]
    public function nothingIsLost(): bool
    {
        $expected = new Number('19.99');
        foreach (Model::recorded('paid') as $paid) {
            $expected += $paid;
        }
        return new Number(Model::rows('accounts')[0]['balance']) == $expected;
    }
}

#[Scenario(database: 'mysql')]
final class KeptInterest extends LostInterest
{
    #[Process]
    public function monthly(Interest $interest): void
    {
        parent::monthly(new LockedInterest(new \PDO('mysql:')));
    }

    #[Process]
    public function bonus(Interest $interest): void
    {
        parent::bonus(new LockedInterest(new \PDO('mysql:')));
    }
}
