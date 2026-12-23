<?php

namespace App\MessageHandler;

use App\Message\Ping;
use App\Message\Question;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use TlaPhp\Php\Model;

class PingHandler
{
    #[AsMessageHandler]
    public function ping(Ping $ping): void
    {
        Model::record('pings', "{$ping->what} {$ping->at->format('Y')} at " . (new \DateTimeImmutable())->format('i:s'));
        match ($ping->what) {
            'ok' => null,
            'final' => throw new UnrecoverableMessageHandlingException('never again'),
            'bad' => throw new \RuntimeException('again'),
        };
    }

    #[AsMessageHandler]
    public function answer(Question $question): int
    {
        return 42;
    }
}
