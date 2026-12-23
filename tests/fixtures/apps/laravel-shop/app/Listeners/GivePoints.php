<?php
namespace App\Listeners;
use App\Events\OrderPlaced;
class GivePoints { public function handle(OrderPlaced $event): void { $event->order->user()->increment('points', 10); } }
