<?php

declare(strict_types=1);

namespace Shop;

/** A row as the tutorial of Laminas has it: the table fills it with exchangeArray(). */
class User
{
    public ?int $id = null;
    public ?string $name = null;
    public ?string $email = null;
    private ?string $password = null;

    public function exchangeArray(array $data): void
    {
        $this->id = !empty($data['id']) ? (int) $data['id'] : null;
        $this->name = $data['name'] ?? null;
        $this->email = $data['email'] ?? null;
        $this->password = $data['password'] ?? null;
    }

    public function isPassword(string $password): bool
    {
        return password_verify($password, (string) $this->password);
    }
}
