<?php

declare(strict_types=1);

namespace App\Model\Entity;

use Cake\ORM\Entity;

class Order extends Entity
{
    protected array $_accessible = ['user_id' => true, 'state' => true, 'lines' => true];
    protected array $_hidden = ['created_at', 'updated_at', 'deleted_at'];
    protected array $_virtual = ['pieces'];

    protected function _getPieces(): ?int
    {
        return $this->has('lines') ? (int) collection($this->lines)->sumOf('amount') : null;
    }
}
