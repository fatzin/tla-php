<?php

namespace App\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use TlaPhp\Php\Model;

class SortedSecond implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [Sorted::class => 'onlyName'];
    }

    public function onlyName(Sorted $event): void { Model::record('sorted', 'only name'); }
}
