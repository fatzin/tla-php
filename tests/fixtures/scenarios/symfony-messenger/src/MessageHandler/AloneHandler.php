<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\Alone;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

#[AsMessageHandler]
final class AloneHandler
{
    public function __invoke(Alone $message): void
    {
        throw new UnrecoverableMessageHandlingException('stop', 3);
    }
}
