<?php

declare(strict_types=1);

namespace App\Ledger;

use Yiisoft\ActiveRecord\ActiveQueryInterface;
use Yiisoft\ActiveRecord\ActiveRecord;
use Yiisoft\ActiveRecord\Trait\MagicPropertiesTrait;
use Yiisoft\ActiveRecord\Trait\MagicRelationsTrait;

/**
 * @property int $id
 * @property string $name
 * @property-read Account[] $accounts
 */
final class Label extends ActiveRecord
{
    use MagicPropertiesTrait;
    use MagicRelationsTrait;

    public function getAccountsQuery(): ActiveQueryInterface
    {
        return $this->hasMany(Account::class, ['id' => 'account_id'])->viaTable('account_label', ['label_id' => 'id']);
    }
}
