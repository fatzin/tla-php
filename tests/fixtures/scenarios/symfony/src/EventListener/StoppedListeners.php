<?php

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use TlaPhp\Php\Model;

#[AsEventListener(event: Stopped::class, method: 'stops', priority: 5)]
#[AsEventListener(event: Stopped::class, method: 'never', priority: 1)]
#[AsEventListener(event: 'custom.name', method: 'named', priority: -3)]
#[AsEventListener(event: Stopped::class, method: 'later', priority: -10)]
class StoppedListeners
{
    public function stops(Stopped $event): void
    {
        Model::record('stopped', 'stops');
        $event->stopPropagation();
    }

    public function never(Stopped $event): void
    {
        Model::record('stopped', 'never');
    }

    public function named(object $event): void
    {
        Model::record('stopped', 'named');
    }

    public function later(Stopped $event): void
    {
        Model::record('stopped', 'later');
    }
}
