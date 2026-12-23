<?php

namespace App\Entities;

use CodeIgniter\Entity\Entity;

class Ticket extends Entity
{
    protected $casts = ['id' => 'integer', 'quantity' => 'integer', 'extras' => '?json-array'];

    public function setEmail(string $email): static
    {
        $this->attributes['email'] = strtolower($email);

        return $this;
    }
}
