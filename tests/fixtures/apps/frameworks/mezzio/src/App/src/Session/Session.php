<?php

declare(strict_types=1);

namespace App\Session;

/** What a request knows of the session. SessionMiddleware reads and writes it. */
final class Session
{
    private bool $isRenewed = false;

    /** @param array<string, mixed> $data */
    public function __construct(private array $data, private readonly array $original)
    {
    }

    public function get(string $name, mixed $default = null): mixed
    {
        return $this->data[$name] ?? $default;
    }

    public function set(string $name, mixed $value): void
    {
        $this->data[$name] = $value;
    }

    /** What is there once. */
    public function take(string $name): mixed
    {
        $value = $this->data[$name] ?? null;
        unset($this->data[$name]);
        return $value;
    }

    public function clear(): void
    {
        $this->data = [];
    }

    public function renew(): void
    {
        $this->isRenewed = true;
    }

    public function isRenewed(): bool
    {
        return $this->isRenewed;
    }

    public function isChanged(): bool
    {
        return $this->data !== $this->original;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->data;
    }
}
