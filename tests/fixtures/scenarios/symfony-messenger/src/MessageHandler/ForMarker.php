<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\Marker;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use TlaPhp\Php\Model;

#[AsMessageHandler(priority: 5)]
final class ForMarker
{
    public function __invoke(Marker $message): void
    {
        Model::record('order', 'interface (priority 5)');
    }
}
