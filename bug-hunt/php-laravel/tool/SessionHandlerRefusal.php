<?php

declare(strict_types=1);

use TlaPhp\Php\Attribute\Invariant;

/** SessionHandlerInterface is a PHP interface of the core. */
final class Handler implements \SessionHandlerInterface
{
    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }
    public function read(string $id): string|false { return ''; }
    public function write(string $id, string $data): bool { return true; }
    public function destroy(string $id): bool { return true; }
    public function gc(int $max_lifetime): int|false { return 0; }
}

final class UsesHandler
{
    private int $writes = 0;

    public function __construct(private Handler $handler = new Handler())
    {
    }

    public function save(): void
    {
        $this->handler->write('id', 'data');
        $this->writes = 1;
    }

    #[Invariant]
    public function fine(): bool
    {
        return $this->writes <= 1;
    }
}
