<?php

namespace App\Observers;

use App\Models\Subscription;
use TlaPhp\Php\Model;

class SubscriptionObserver
{
    public function created(Subscription $subscription): void
    {
        Model::record('observed', $subscription->plan);
    }
}
