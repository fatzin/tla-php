<?php

declare(strict_types=1);

namespace App\Payment;

final readonly class HttpGateway implements Gateway
{
    public function __construct(private string $url, private int $retries, private string $currency)
    {
    }

    public function describe(): string
    {
        return "{$this->url} {$this->retries} {$this->currency}";
    }
}
