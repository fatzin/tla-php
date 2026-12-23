<?php

declare(strict_types=1);

namespace App\Ledger;

use DateTimeImmutable;
use Yiisoft\ActiveRecord\ActiveQueryInterface;
use Yiisoft\ActiveRecord\ActiveRecord;
use Yiisoft\ActiveRecord\Trait\PrivatePropertiesTrait;

class Account extends ActiveRecord
{
    use PrivatePropertiesTrait;

    public int $id;
    public string $owner;
    public ?DateTimeImmutable $opened_at = null;
    protected int $balance = 0;
    protected int $version = 0;

    public function tableName(): string
    {
        return '{{%account}}';
    }

    public function getBalance(): int
    {
        return $this->balance;
    }

    public function withdraw(int $amount): void
    {
        if ($amount > $this->balance) {
            throw new NotEnoughMoney("{$this->owner} has {$this->balance}");
        }
        $this->balance -= $amount;
    }

    public function deposit(int $amount): void
    {
        $this->balance += $amount;
    }

    public function relationQuery(string $name): ActiveQueryInterface
    {
        return match ($name) {
            'entries' => $this->hasMany(Entry::class, ['account_id' => 'id'])->inverseOf('account'),
            'labels' => $this->hasMany(Label::class, ['id' => 'label_id'])->viaTable('account_label', ['account_id' => 'id']),
            default => parent::relationQuery($name),
        };
    }

    /** @return Entry[] */
    public function getEntries(): array
    {
        return $this->relation('entries');
    }
}
