<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\Twice;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class TwiceB
{
    public function __invoke(Twice $message): int
    {
        return 2;
    }
}
