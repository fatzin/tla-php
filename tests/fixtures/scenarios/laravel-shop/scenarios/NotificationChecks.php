<?php

namespace Scenarios;

use App\Mail\OrderReceipt;
use App\Mail\Welcome;
use App\Models\Order;
use App\Models\User;
use App\Notifications\NowNotice;
use App\Notifications\OrderShipped;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

// Each check runs in Laravel too; what it answers there is in answers/NotificationChecks.json. One worker, so that the order is the same.

#[Scenario]
final class NotifySentNow
{
    #[Process]
    public function run(): void
    {
        $user = User::factory()->create();
        $user->notify(new NowNotice());
        Notification::send([$user, User::factory()->create()], new NowNotice());
        Notification::sendNow($user, new NowNotice());
        $user->notifyNow(new NowNotice(), ['database']);
        Notification::route('tap-only', 'x')->notify(new \App\Notifications\TapOnly());
        H::answer([
            'tap' => array_map(fn ($tap) => [class_basename($tap[0]), class_basename($tap[1])], Model::recorded('tap')),
            'database rows' => DB::table('notifications')->count(),
            'row' => (function () { $row = DB::table('notifications')->first(); return [$row->type, $row->notifiable_type, json_decode($row->data, true), strlen($row->id), $row->read_at]; })(),
            'unread' => User::find(1)->unreadNotifications()->count(),
            'data through the model' => User::find(1)->notifications()->first()->data,
        ]);
    }
}

#[Scenario]
final class NotifyQueued
{
    #[Process]
    public function run(): void
    {
        $order = Order::factory()->create(['total_cents' => 500]);
        $user = $order->user;
        $user->notify(new OrderShipped($order));
        Model::record('after notify', Model::waiting());
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(['waiting after notify' => Model::recorded('after notify')[0], 'tap' => Model::recorded('tap'), 'rows' => DB::table('notifications')->count(), 'queue left' => Model::waiting(), 'failed' => Model::failed()]);
    }
}

#[Scenario]
final class NotifyQueuedFails
{
    #[Process]
    public function run(): void
    {
        $order = Order::factory()->create();
        $order->user->notify(new OrderShipped($order, [\App\Channels\TapChannel::class, \App\Channels\BrokenChannel::class]));
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(['tap' => count(Model::recorded('tap')), 'failed' => Model::failed(), 'queue left' => Model::waiting()]);
    }
}

#[Scenario]
final class MailSentAndQueued
{
    #[Process]
    public function run(): void
    {
        $order = Order::factory()->has(\App\Models\OrderItem::factory()->count(2), 'items')->create();
        Mail::to($order->user)->send(new Welcome());
        Mail::to('a@example.com')->cc('b@example.com')->queue(new OrderReceipt($order));
        Mail::to('a@example.com')->later(60, new OrderReceipt($order));
        Model::record('after', [Model::waiting(), Model::recorded('mail')]);
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(['before the worker' => Model::recorded('after')[0], 'mails' => array_map('class_basename', Model::recorded('mail')), 'built' => Model::recorded('mail built'), 'queue left' => Model::waiting(), 'failed' => Model::failed()]);
    }
}
