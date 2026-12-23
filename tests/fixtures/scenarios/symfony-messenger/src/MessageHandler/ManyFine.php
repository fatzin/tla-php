<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\Many;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use TlaPhp\Php\Model;

#[AsMessageHandler(priority: 3)]
final class ManyFine
{
    public function __invoke(Many $message): string
    {
        Model::record('many', 'fine');

        return 'ok';
    }
}
