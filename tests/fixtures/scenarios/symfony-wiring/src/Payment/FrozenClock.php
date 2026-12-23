<?php

declare(strict_types=1);

namespace App\Payment;

final class FrozenClock implements Clock
{
    public function name(): string
    {
        return 'frozen';
    }
}
