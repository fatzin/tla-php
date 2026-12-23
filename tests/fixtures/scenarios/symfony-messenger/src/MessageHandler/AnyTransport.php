<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\Filtered;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use TlaPhp\Php\Model;

#[AsMessageHandler]
final class AnyTransport
{
    public function __invoke(Filtered $message): void
    {
        Model::record('filtered', 'any');
    }
}
