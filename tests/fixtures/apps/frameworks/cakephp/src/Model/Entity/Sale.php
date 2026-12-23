<?php

declare(strict_types=1);

namespace App\Model\Entity;

use Cake\ORM\Entity;

class Sale extends Entity
{
    protected array $_accessible = ['product_id' => true, 'sold_at' => true];
}
