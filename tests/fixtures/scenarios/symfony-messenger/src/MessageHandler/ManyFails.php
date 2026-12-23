<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\Many;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use TlaPhp\Php\Model;

#[AsMessageHandler(priority: 2)]
final class ManyFails
{
    public function __invoke(Many $message): void
    {
        Model::record('many', 'fails');
        throw new \RuntimeException('first', 7);
    }
}
