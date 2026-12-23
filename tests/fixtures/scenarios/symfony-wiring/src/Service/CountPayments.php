<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
final class CountPayments
{
    public function __invoke(OrderPaid $event): void
    {
        $event->seen++;
    }
}
