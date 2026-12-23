<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\EitherOne;
use App\Message\EitherTwo;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use TlaPhp\Php\Model;

#[AsMessageHandler]
final class Either
{
    public function __invoke(EitherOne|EitherTwo $message): void
    {
        Model::record('either', substr($message::class, strrpos($message::class, '\\') + 1));
    }
}
