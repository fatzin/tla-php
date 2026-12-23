<?php

namespace App\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use TlaPhp\Php\Model;

class BookedSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [Booked::class => ['onBooked', 10]];
    }

    public function onBooked(Booked $event): void
    {
        Model::record('heard', "subscriber {$event->id}");
    }
}
