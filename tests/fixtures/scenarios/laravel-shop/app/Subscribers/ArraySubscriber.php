<?php

namespace App\Subscribers;

use TlaPhp\Php\Model;

class ArraySubscriber
{
    public function handle($event): void
    {
        Model::record('subscriber', 'array');
    }

    public function subscribe($events): array
    {
        return ['order.placed' => 'handle', 'order.*' => 'handle'];
    }
}
