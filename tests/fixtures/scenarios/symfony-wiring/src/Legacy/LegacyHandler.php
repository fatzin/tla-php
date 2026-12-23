<?php

declare(strict_types=1);

namespace App\Legacy;

use TlaPhp\Php\Model;

/** Nothing in the class says it is a handler: the tag of services.yaml does. */
final class LegacyHandler
{
    public function __invoke(LegacyMessage $message): void
    {
        Model::record('heard', 'legacy handler');
    }
}
