<?php

declare(strict_types=1);

namespace App\Ledger;

use Yiisoft\ActiveRecord\ActiveQueryInterface;
use Yiisoft\ActiveRecord\ActiveRecord;
use Yiisoft\ActiveRecord\Trait\RepositoryTrait;

final class Entry extends ActiveRecord
{
    use RepositoryTrait;

    public int $id;
    public int $account_id;
    public int $amount;
    public ?string $request = null;

    public function tableName(): string
    {
        return 'entry';
    }

    public function relationQuery(string $name): ActiveQueryInterface
    {
        return match ($name) {
            'account' => $this->hasOne(Account::class, ['id' => 'account_id']),
            default => parent::relationQuery($name),
        };
    }
}
