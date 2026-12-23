<?php

declare(strict_types=1);

namespace App\Payment;

interface Gateway
{
    public function describe(): string;
}
