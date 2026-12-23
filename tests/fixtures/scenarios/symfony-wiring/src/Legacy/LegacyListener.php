<?php

declare(strict_types=1);

namespace App\Legacy;

use TlaPhp\Php\Model;

/** The same for a listener. */
final class LegacyListener
{
    public function onEvent(LegacyEvent $event): void
    {
        Model::record('heard', 'legacy listener');
    }
}
