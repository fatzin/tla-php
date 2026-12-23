<?php

declare(strict_types=1);

namespace App\Shop;

/** A file that one process at a time makes, and the others wait for. */
final class ReportCache
{
    private const string FILE = __DIR__ . '/../../var/cache/report.json';

    public function get(callable $make): array
    {
        is_dir(dirname(self::FILE)) || @mkdir(dirname(self::FILE), recursive: true);
        $file = fopen(self::FILE, 'c+');
        flock($file, LOCK_SH);
        $text = stream_get_contents($file);
        if ($text === '') {
            flock($file, LOCK_EX);
            rewind($file);
            $text = stream_get_contents($file);
            if ($text === '') {
                fwrite($file, $text = json_encode($make(), JSON_THROW_ON_ERROR));
                fflush($file);
            }
        }
        flock($file, LOCK_UN);
        fclose($file);
        return json_decode($text, true, flags: JSON_THROW_ON_ERROR);
    }

    public function forget(): void
    {
        if (is_file(self::FILE)) {
            unlink(self::FILE);
        }
    }
}
