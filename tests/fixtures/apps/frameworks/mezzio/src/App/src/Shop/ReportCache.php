<?php

declare(strict_types=1);

namespace App\Shop;

/** A file that is written beside its place and moved there, so nobody reads half of it. */
final class ReportCache
{
    private readonly string $file;

    public function __construct(string $directory)
    {
        $this->file = "{$directory}/report.php";
    }

    public function get(callable $make): array
    {
        $kept = is_file($this->file) ? include $this->file : null;
        if (is_array($kept)) {
            return $kept;
        }
        $value = $make();
        $new = tempnam(dirname($this->file), 'report');
        file_put_contents($new, '<?php return ' . var_export($value, true) . ';');
        rename($new, $this->file);
        return $value;
    }

    public function forget(): void
    {
        @unlink($this->file);
    }
}
