<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** What the host opens for php://output, php://stdout and php://stderr of the program. */
final class ShownStream
{
    /** @var resource|null */
    public $context;
    private ?Disk $disk = null;
    private string $name = '';

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        [$this->disk, $rest] = Disk::read($path);
        $this->name = substr($rest, strlen('out://'));
        return true;
    }

    public function stream_write(string $text): int
    {
        $this->disk?->write($this->name, $text);
        return strlen($text);
    }

    public function stream_read(int $length): string|false
    {
        return '';
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_flush(): bool
    {
        return true;
    }

    public function stream_close(): void
    {
    }

    /** @return array<int|string, int>|false */
    public function stream_stat(): array|false
    {
        return ['dev' => 0, 'ino' => 0, 'mode' => 0o20620, 'nlink' => 1, 'uid' => 0, 'gid' => 0, 'rdev' => 0, 'size' => 0, 'atime' => 0, 'mtime' => 0, 'ctime' => 0, 'blksize' => 1024, 'blocks' => 0];
    }

    public function stream_set_option(int $option, int $first, ?int $second): bool
    {
        return false;
    }

    public function stream_lock(int $operation): bool
    {
        return true;
    }
}
