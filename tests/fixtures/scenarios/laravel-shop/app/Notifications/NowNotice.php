<?php

namespace App\Notifications;

use App\Channels\TapChannel;
use Illuminate\Notifications\Notification;

class NowNotice extends Notification
{
    public function via(object $notifiable): array
    {
        return [TapChannel::class, 'skipped', 'database'];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $channel !== 'skipped';
    }

    public function toArray(object $notifiable): array
    {
        return ['n' => 1];
    }
}
