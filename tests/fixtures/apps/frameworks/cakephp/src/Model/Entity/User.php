<?php

declare(strict_types=1);

namespace App\Model\Entity;

use Cake\ORM\Entity;

class User extends Entity
{
    protected array $_accessible = ['name' => true, 'email' => true, 'password' => true];
    protected array $_hidden = ['password', 'created_at'];

    protected function _setPassword(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
    }
}
