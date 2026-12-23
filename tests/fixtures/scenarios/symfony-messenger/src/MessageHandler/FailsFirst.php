<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\Retried;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use TlaPhp\Php\Model;

#[AsMessageHandler(priority: 2)]
final class FailsFirst
{
    public function __invoke(Retried $message): void
    {
        Model::record('retried', 'ordinary');
        throw new \RuntimeException('again');
    }
}
