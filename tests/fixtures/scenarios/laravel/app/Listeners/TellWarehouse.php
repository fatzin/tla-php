<?php

namespace App\Listeners;

use App\Events\OrderPlaced;
use Illuminate\Contracts\Queue\ShouldQueue;
use TlaPhp\Php\Model;

class TellWarehouse implements ShouldQueue
{
    public $tries = 2;

    public function handle(OrderPlaced $event): void
    {
        Model::record('warehouse', $event->order->id);
    }
}
