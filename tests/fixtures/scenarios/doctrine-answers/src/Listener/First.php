<?php

namespace App\Listener;

use App\Log;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;

#[AsDoctrineListener(event: Events::prePersist, priority: 10)]
final class First
{
    public function __invoke(PrePersistEventArgs $event): void { Log::add('first ' . $event->getObject()->name); }
}
