<?php

declare(strict_types=1);

namespace App\Listener;

use App\Legacy\Seen;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use TlaPhp\Php\Model;

#[AsEventListener]
final class IncludedListener
{
    public function __invoke(Seen $event): void
    {
        Model::record('seen', 'included');
    }
}
