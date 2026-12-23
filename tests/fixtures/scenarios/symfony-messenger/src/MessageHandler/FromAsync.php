<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\Filtered;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use TlaPhp\Php\Model;

#[AsMessageHandler(fromTransport: 'async')]
final class FromAsync
{
    public function __invoke(Filtered $message): void
    {
        Model::record('filtered', 'from async');
    }
}
