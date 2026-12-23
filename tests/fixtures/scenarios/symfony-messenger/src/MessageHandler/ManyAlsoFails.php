<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\Many;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use TlaPhp\Php\Model;

#[AsMessageHandler(priority: 1)]
final class ManyAlsoFails
{
    public function __invoke(Many $message): void
    {
        Model::record('many', 'also fails');
        throw new \LogicException('second');
    }
}
