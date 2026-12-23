<?php

namespace App\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use TlaPhp\Php\Model;

/** Its name comes before that of the listener, and it still comes after it: services with a listener tag are added first. */
class AMovedSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [Moved::class => 'onMoved'];
    }

    public function onMoved(Moved $event): void
    {
        Model::record('moved', 'subscriber');
    }
}
