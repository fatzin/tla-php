<?php

namespace App\Subscribers;

use Illuminate\Events\Dispatcher;
use TlaPhp\Php\Model;

class OrderSubscriber
{
    public function onPlaced($event): void
    {
        Model::record('subscriber', 'placed');
    }

    public function onShipped($event): void
    {
        Model::record('subscriber', 'shipped');
    }

    public function subscribe(Dispatcher $events): void
    {
        $events->listen('order.placed', [static::class, 'onPlaced']);
        $events->listen('order.shipped', static::class . '@onShipped');
    }
}
