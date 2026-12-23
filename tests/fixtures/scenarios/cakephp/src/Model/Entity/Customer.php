<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Cake\ORM\Entity;

class Customer extends Entity
{
    protected array $_accessible = ['email' => true, 'active' => true, 'credit' => false];

    protected array $_virtual = ['domain'];

    protected function _setEmail(string $email): string
    {
        return strtolower($email);
    }

    protected function _getDomain(): string
    {
        return explode('@', $this->email)[1];
    }
}
