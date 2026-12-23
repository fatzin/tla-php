<?php

namespace App\Entities;

use CodeIgniter\Entity\Entity;

class Note extends Entity
{
    protected $casts = ['id' => 'integer', 'score' => 'int', 'price' => '?float', 'flag' => 'boolean', 'meta' => '?json-array'];

    protected function setBody(string $body)
    {
        $this->attributes['body'] = trim($body);

        return $this;
    }

    protected function getBody(): string
    {
        return strtoupper($this->attributes['body'] ?? '');
    }
}
