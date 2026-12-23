<?php

declare(strict_types=1);

namespace App\Service;

use App\Payment\Gateway;
use Symfony\Component\DependencyInjection\Attribute\Target;

/** Which gateway each parameter gets: the alias of the type, the named alias of the name, the one of #[Target]. */
final readonly class Named
{
    public function __construct(private Gateway $gateway, private Gateway $free, #[Target('free')] private Gateway $targeted)
    {
    }

    /** @return list<string> */
    public function describe(): array
    {
        return [$this->gateway->describe(), $this->free->describe(), $this->targeted->describe()];
    }
}
