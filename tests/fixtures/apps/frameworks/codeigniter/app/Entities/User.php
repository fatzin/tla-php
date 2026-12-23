<?php

namespace App\Entities;

use CodeIgniter\Entity\Entity;

class User extends Entity
{
    protected $casts = ['id' => 'integer'];
    protected $dates = ['created_at'];

    protected function setPassword(string $password): static
    {
        $this->attributes['password'] = password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
        return $this;
    }

    public function jsonSerialize(): array
    {
        return array_diff_key(parent::jsonSerialize(), ['password' => 1, 'created_at' => 1]);
    }
}
