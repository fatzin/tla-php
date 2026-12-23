<?php

declare(strict_types=1);

namespace App\Excluded;

use App\Legacy\Seen;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use TlaPhp\Php\Model;

/** In a directory that services.yaml excludes: not a service. */
#[AsEventListener]
final class ExcludedListener
{
    public function __invoke(Seen $event): void
    {
        Model::record('seen', 'excluded');
    }
}
