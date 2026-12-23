<?php

declare(strict_types=1);

namespace App\Payment;

use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(Clock::class)]
final class SystemClock implements Clock
{
    public function name(): string
    {
        return 'system';
    }
}
