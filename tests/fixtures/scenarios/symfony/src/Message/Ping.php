<?php

namespace App\Message;

use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage('async')]
class Ping
{
    public function __construct(public string $what, public \DateTimeImmutable $at = new \DateTimeImmutable('2025-01-01'))
    {
    }
}
