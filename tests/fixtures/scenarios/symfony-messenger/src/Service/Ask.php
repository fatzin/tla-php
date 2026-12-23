<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/** A service that asks the bus a question and wants one answer. */
final class Ask
{
    use HandleTrait;

    public function __construct(MessageBusInterface $messageBus)
    {
        $this->messageBus = $messageBus;
    }

    public function ask(object $message): mixed
    {
        return $this->handle($message);
    }
}
