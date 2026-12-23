<?php

declare(strict_types=1);

namespace App\Payment;

final class FreeGateway implements Gateway
{
    public function describe(): string
    {
        return 'free';
    }
}
