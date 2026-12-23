<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Embeddable]
class Price
{
    public function __construct(
        #[ORM\Column] public readonly int $amount,
        #[ORM\Column(length: 3)] public readonly string $currency,
    ) {
    }
}
