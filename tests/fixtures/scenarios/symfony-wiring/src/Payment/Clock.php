<?php

declare(strict_types=1);

namespace App\Payment;

interface Clock
{
    public function name(): string;
}
