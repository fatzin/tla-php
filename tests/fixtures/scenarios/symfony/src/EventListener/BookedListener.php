<?php

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use TlaPhp\Php\Model;

#[AsEventListener]
class BookedListener
{
    public function __invoke(Booked $event): void
    {
        Model::record('heard', "listener {$event->id}");
    }
}
