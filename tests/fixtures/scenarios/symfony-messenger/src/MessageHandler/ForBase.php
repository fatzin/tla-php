<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\Base;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use TlaPhp\Php\Model;

#[AsMessageHandler(priority: 10)]
final class ForBase
{
    public function __invoke(Base $message): void
    {
        Model::record('order', 'base (priority 10)');
    }
}
