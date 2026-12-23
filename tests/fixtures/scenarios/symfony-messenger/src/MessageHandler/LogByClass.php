<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\ByClass;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use TlaPhp\Php\Model;

#[AsMessageHandler]
final class LogByClass
{
    public function __invoke(ByClass $message): void
    {
        Model::record('by class', 'handled');
    }
}
