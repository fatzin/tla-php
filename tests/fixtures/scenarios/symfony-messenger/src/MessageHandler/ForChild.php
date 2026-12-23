<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\Child;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use TlaPhp\Php\Model;

#[AsMessageHandler]
final class ForChild
{
    public function __invoke(Child $message): void
    {
        Model::record('order', 'child (priority 0)');
    }
}
