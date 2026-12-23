<?php

namespace App\Channels;

use Illuminate\Notifications\Notification;
use TlaPhp\Php\Model;

class TapChannel
{
    public function send($notifiable, Notification $notification): string
    {
        Model::record('tap', [$notifiable::class, $notification::class, method_exists($notification, 'toTap') ? $notification->toTap($notifiable) : null]);

        return 'tapped';
    }
}
