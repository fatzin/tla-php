<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\Asked;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use TlaPhp\Php\Model;

#[AsMessageHandler]
final class AsksToWait
{
    public function __invoke(Asked $message): void
    {
        Model::record('asked', \Symfony\Component\Clock\Clock::get()->now()->getTimestamp() - 1767225600);
        if (count(Model::recorded('asked')) < 5) {
            throw new RecoverableMessageHandlingException('in a while', 0, null, 7000);
        }
    }
}
