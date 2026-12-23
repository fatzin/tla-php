<?php

declare(strict_types=1);

namespace Shop;

class ReportCache
{
    public function __construct(private readonly string $directory)
    {
    }

    public function get(callable $make): array
    {
        $file = "{$this->directory}/report.cache";
        $kept = is_readable($file) ? file_get_contents($file) : false;
        if ($kept !== false) {
            [$until, $value] = unserialize($kept, ['allowed_classes' => false]);
            if ($until > time()) {
                return $value;
            }
        }
        $value = $make();
        is_dir($this->directory) || mkdir($this->directory, 0777, true);
        file_put_contents($file, serialize([time() + 300, $value]), LOCK_EX);
        return $value;
    }

    public function forget(): void
    {
        array_map(unlink(...), glob("{$this->directory}/*.cache"));
    }
}
