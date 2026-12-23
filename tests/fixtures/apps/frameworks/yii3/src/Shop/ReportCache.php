<?php

declare(strict_types=1);

namespace App\Shop;

/** A value in a file, which is locked while it is made: one process makes it, and the others wait for it. */
final readonly class ReportCache
{
    public function __construct(private string $file)
    {
    }

    public function get(callable $make): array
    {
        $stream = fopen($this->file, 'c+');
        try {
            flock($stream, LOCK_EX);
            $text = stream_get_contents($stream);
            if ($text !== '') {
                return json_decode($text, true, flags: JSON_THROW_ON_ERROR);
            }
            $value = $make();
            fwrite($stream, json_encode($value, JSON_THROW_ON_ERROR));
            return $value;
        } finally {
            flock($stream, LOCK_UN);
            fclose($stream);
        }
    }

    public function forget(): void
    {
        file_put_contents($this->file, '', LOCK_EX);
    }
}
