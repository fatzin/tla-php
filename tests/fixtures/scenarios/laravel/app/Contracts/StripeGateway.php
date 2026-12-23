<?php

namespace App\Contracts;

class StripeGateway implements Gateway
{
    public function __construct(private string $key)
    {
    }

    public function name(): string
    {
        return "stripe {$this->key}";
    }
}
