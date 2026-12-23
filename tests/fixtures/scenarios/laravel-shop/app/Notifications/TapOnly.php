<?php

namespace App\Notifications;

use App\Channels\TapChannel;
use Illuminate\Notifications\Notification;

class TapOnly extends Notification
{
    public function via($notifiable): array
    {
        return [TapChannel::class];
    }
}
