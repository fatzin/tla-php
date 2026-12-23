<?php

namespace App\Channels;

use Illuminate\Notifications\Notification;

class BrokenChannel
{
    public function send($notifiable, Notification $notification): void
    {
        throw new \RuntimeException('the channel is down');
    }
}
