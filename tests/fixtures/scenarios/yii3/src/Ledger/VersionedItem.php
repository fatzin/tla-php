<?php

declare(strict_types=1);

namespace App\Ledger;

use Yiisoft\ActiveRecord\OptimisticLockInterface;

final class VersionedItem extends Item implements OptimisticLockInterface
{
    public function optimisticLockPropertyName(): string
    {
        return 'version';
    }
}
