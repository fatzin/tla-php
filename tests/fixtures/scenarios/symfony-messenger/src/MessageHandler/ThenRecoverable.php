<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\Retried;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use TlaPhp\Php\Model;

#[AsMessageHandler(priority: 1)]
final class ThenRecoverable
{
    public function __invoke(Retried $message): void
    {
        Model::record('retried', 'recoverable');
        throw new RecoverableMessageHandlingException('later');
    }
}
