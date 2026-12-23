<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\Filtered;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use TlaPhp\Php\Model;

#[AsMessageHandler(fromTransport: 'audit')]
final class FromAudit
{
    public function __invoke(Filtered $message): void
    {
        Model::record('filtered', 'from audit');
    }
}
