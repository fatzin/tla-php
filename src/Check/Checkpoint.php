<?php

declare(strict_types=1);

namespace TlaPhp\Check;

use TlaPhp\Error\TlaConfigError;

/**
 * A search saved in a file, to go on with later. The file is a list of
 * records, each with a letter for what it holds, and ends in a hash of all of
 * it. It holds arrays, numbers and strings only, never objects.
 */
final readonly class Checkpoint
{
    private const string MAGIC = "TLA-PHP checkpoint 1\n";
    private const string FILE = 'checkpoint';
    private const string HEADER = 'H';
    private const string END = 'E';

    /**
     * @param int $seed of the random choices of the search
     * @param array<string, string> $signature what the search depends on; see differences
     */
    private function __construct(public string $directory, public int $seed, private array $signature)
    {
    }

    /**
     * Reads the start of a checkpoint and makes sure it is whole.
     *
     * @param string $id its directory, as printed when it was written, or the name of one in `$home`
     */
    public static function open(string $id, string $home): self
    {
        $directory = rtrim($id, '/');
        if (!is_file("{$directory}/" . self::FILE) && is_file("{$home}/{$directory}/" . self::FILE)) {
            $directory = "{$home}/{$directory}";
        }
        $path = "{$directory}/" . self::FILE;
        if (!is_file($path)) {
            throw new TlaConfigError("There is no checkpoint in {$directory} (-recover needs the directory that -checkpoint printed)");
        }
        $header = null;
        foreach (self::readRecords($path) as [$kind, $data]) {
            $header ??= $kind === self::HEADER ? self::decode($data) : [];
        }
        if (!is_int($header['seed'] ?? null) || !is_array($header['signature'] ?? null)) {
            throw new TlaConfigError("The checkpoint in {$directory} is damaged");
        }
        return new self($directory, $header['seed'], $header['signature']);
    }

    /**
     * Replaces the checkpoint of a directory. The one before stays until the new
     * one is whole.
     *
     * @param array<string, string> $signature
     * @param iterable<string, mixed> $records values without objects, by the letter of their kind
     * @return bool whether it could be written
     */
    public static function write(string $directory, int $seed, array $signature, iterable $records): bool
    {
        if (!is_dir($directory) && !@mkdir($directory, 0o777, true) && !is_dir($directory)) {
            return false;
        }
        $path = "{$directory}/" . self::FILE;
        $temporary = "{$path}." . getmypid();
        $file = @fopen($temporary, 'w');
        if ($file === false) {
            return false;
        }
        $isWhole = false;
        try {
            $hash = hash_init('xxh128');
            $put = static function (string $data) use ($file, $hash): bool {
                hash_update($hash, $data);
                return @fwrite($file, $data) === strlen($data);
            };
            $record = static fn (string $kind, string $data): bool => $put($kind . pack('J', strlen($data))) && $put($data);
            $isWhole = $put(self::MAGIC) && $record(self::HEADER, serialize(['seed' => $seed, 'signature' => $signature]));
            foreach ($records as $kind => $value) {
                $isWhole = $isWhole && $record($kind, serialize($value));
            }
            $end = self::END . pack('J', 16) . hash_final($hash, true);
            $isWhole = $isWhole && @fwrite($file, $end) === strlen($end) && fflush($file) && fsync($file);
        } finally {
            fclose($file);
            if (!$isWhole || !@rename($temporary, $path)) {
                @unlink($temporary);
                $isWhole = false;
            }
        }
        return $isWhole;
    }

    /** Deletes the checkpoint of a directory, and the directory when nothing else is in it. */
    public static function remove(string $directory): void
    {
        @unlink("{$directory}/" . self::FILE);
        @rmdir($directory);
    }

    /**
     * What this search depends on that is not as it was.
     *
     * @param array<string, string> $signature
     * @return list<string>
     */
    public function differences(array $signature): array
    {
        $differences = [];
        foreach ($signature + $this->signature as $name => $_) {
            if (($signature[$name] ?? null) !== ($this->signature[$name] ?? null)) {
                $differences[] = (string) $name;
            }
        }
        return $differences;
    }

    /** @return iterable<array{string, mixed}> letter and value of each record */
    public function read(): iterable
    {
        foreach (self::readRecords("{$this->directory}/" . self::FILE) as [$kind, $data]) {
            if ($kind !== self::HEADER) {
                yield [$kind, self::decode($data)];
            }
        }
    }

    private static function decode(string $data): mixed
    {
        return @unserialize($data, ['allowed_classes' => false]);
    }

    /** @return iterable<array{string, string}> */
    private static function readRecords(string $path): iterable
    {
        $file = @fopen($path, 'r');
        $damaged = new TlaConfigError("The checkpoint {$path} is damaged");
        if ($file === false) {
            throw new TlaConfigError("Cannot read {$path}");
        }
        try {
            if (fread($file, strlen(self::MAGIC)) !== self::MAGIC) {
                throw new TlaConfigError("{$path} is not a checkpoint of this version of TLA-PHP");
            }
            $left = fstat($file)['size'] - strlen(self::MAGIC);
            $hash = hash_init('xxh128');
            hash_update($hash, self::MAGIC);
            while (true) {
                $head = (string) fread($file, 9);
                if (strlen($head) !== 9) {
                    throw $damaged;
                }
                $length = unpack('J', $head, 1)[1];
                $left -= 9 + $length;
                if ($length < 0 || $left < 0) {
                    throw $damaged;
                }
                $data = $length === 0 ? '' : (string) stream_get_contents($file, $length);
                if ($head[0] === self::END) {
                    if ($left !== 0 || $data !== hash_final($hash, true)) {
                        throw $damaged;
                    }
                    return;
                }
                hash_update($hash, $head);
                hash_update($hash, $data);
                yield [$head[0], $data];
            }
        } finally {
            fclose($file);
        }
    }
}
