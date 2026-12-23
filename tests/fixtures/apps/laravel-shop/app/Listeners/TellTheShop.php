<?php
namespace App\Listeners;
use App\Events\OrderPlaced;
use App\Notifications\NewOrder;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Notification;
class TellTheShop implements ShouldQueue
{
    public bool $afterCommit = true;
    public function handle(OrderPlaced $event): void { Notification::send(User::where('is_admin', true)->get(), new NewOrder($event->order)); }
}
