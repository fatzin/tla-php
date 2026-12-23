<?php

namespace App\Models;

use App\Casts\Money;
use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Model;

class Invoice extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'amount' => Money::class,
            'meta' => AsArrayObject::class,
            'tags' => AsCollection::class,
            'paid_at' => 'datetime',
            'is_open' => 'boolean',
            'rate' => 'float',
            'settings' => 'array',
        ];
    }
}
