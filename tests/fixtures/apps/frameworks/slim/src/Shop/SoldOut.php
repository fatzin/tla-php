<?php

declare(strict_types=1);

namespace App\Shop;

final class SoldOut extends \DomainException
{
    public function __construct(public readonly int $product)
    {
        parent::__construct("Product {$product} is sold out");
    }
}
