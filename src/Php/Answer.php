<?php

declare(strict_types=1);

namespace TlaPhp\Php;

/** What the application answered to a request of a scenario. */
final class Answer
{
    /** @param array<string, string> $headers by their names in lower case */
    public function __construct(public readonly int $status, public readonly string $body = '', public readonly array $headers = [])
    {
    }

    public function json(): mixed
    {
        return json_decode($this->body, true);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /** Whether the application did what it was asked: a status below 400. */
    public function isOk(): bool
    {
        return $this->status < 400;
    }
}
