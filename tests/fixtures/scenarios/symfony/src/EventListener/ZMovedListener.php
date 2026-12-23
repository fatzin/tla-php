<?php

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use TlaPhp\Php\Model;

#[AsEventListener]
class ZMovedListener
{
    public function __invoke(Moved $event): void
    {
        Model::record('moved', 'listener');
    }
}
