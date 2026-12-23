<?php

declare(strict_types=1);

namespace App\Legacy;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use TlaPhp\Php\Model;

/** Its definition in services.yaml turns autoconfiguration off, so the attribute does nothing. */
#[AsEventListener]
final class NotConfigured
{
    public function __invoke(Seen $event): void
    {
        Model::record('seen', 'not configured');
    }
}
