<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\Capped;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use TlaPhp\Php\Model;

#[AsMessageHandler]
final class Fails
{
    public function __invoke(Capped $message): void
    {
        Model::record('capped', \Symfony\Component\Clock\Clock::get()->now()->getTimestamp() - 1767225600);
        throw new \RuntimeException('always');
    }
}
