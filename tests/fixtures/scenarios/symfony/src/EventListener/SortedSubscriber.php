<?php

namespace App\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use TlaPhp\Php\Model;

/** The three ways to subscribe to an event. */
class SortedSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [Sorted::class => [['low', -5], ['high', 20], ['middle']]];
    }

    public function low(Sorted $event): void { Model::record('sorted', 'low'); }
    public function high(Sorted $event): void { Model::record('sorted', 'high'); }
    public function middle(Sorted $event): void { Model::record('sorted', 'middle'); }
}
