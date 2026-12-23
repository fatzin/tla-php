<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\Both;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use TlaPhp\Php\Model;

#[AsMessageHandler]
final class LogBoth
{
    public function __invoke(Both $message): void
    {
        Model::record('both', 'handled');
    }
}
