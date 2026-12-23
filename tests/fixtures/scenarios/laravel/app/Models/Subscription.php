<?php

namespace App\Models;

use App\Observers\SubscriptionObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

#[ObservedBy(SubscriptionObserver::class)]
class Subscription extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $casts = ['price' => 'decimal:2'];
}
