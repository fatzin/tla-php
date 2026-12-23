<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/**
 * The files of a disk that processes share, as `Storage` of Laravel uses it. Each command is one operation of the world.
 * A file is an entry `fs:{disk}:{path}` of the cache of the world: `['#file' => text, 'at' => the time it was written]`.
 */
final class FileData
{
    /**
     * @param array<string, mixed> $state
     * @param list<mixed> $a
     */
    public static function run(array &$state, string $command, array $a): mixed
    {
        $self = new self($state);
        $method = 'do' . ucfirst($command);
        if (!method_exists($self, $method)) {
            throw new NotModelled("The file command {$command} is not modelled");
        }

        return $self->{$method}(...$a);
    }

    /** @param array<string, mixed> $state */
    private function __construct(private array &$state)
    {
    }

    private static function key(string $disk, string $path): string { return "fs:{$disk}:{$path}"; }

    private function file(string $disk, string $path): ?array
    {
        $entry = $this->state['cache'][self::key($disk, $path)][0] ?? null;

        return is_array($entry) ? $entry : null;
    }

    private function save(string $disk, string $path, string $contents, ?int $at = null): void
    {
        $this->state['cache'][self::key($disk, $path)] = [['#file' => $contents, 'at' => $at ?? $this->state['now']], null];
        ksort($this->state['cache']);
    }

    /** @param int|null $at the time that it says it was written, when that is another one than now */
    public function doPut(string $disk, string $path, string $contents, ?int $at = null): bool
    {
        $this->save($disk, $path, $contents, $at);

        return true;
    }

    /** For a mode with an x: it fails when the file is there. */
    public function doCreate(string $disk, string $path): bool { return !$this->doExists($disk, $path) && $this->doPut($disk, $path, ''); }

    /** @param string $given what the file has before anybody writes it */
    public function doAdd(string $disk, string $path, string $text, string $given): bool { return $this->doPut($disk, $path, ($this->doGet($disk, $path) ?? $given) . $text); }

    public function doGet(string $disk, string $path): ?string { return $this->file($disk, $path)['#file'] ?? null; }
    public function doExists(string $disk, string $path): bool { return $this->file($disk, $path) !== null; }
    public function doSize(string $disk, string $path): ?int { $file = $this->file($disk, $path); return $file === null ? null : strlen($file['#file']); }
    public function doTime(string $disk, string $path): ?int { return $this->file($disk, $path)['at'] ?? null; }

    /** @param string $given what the file has before anybody writes it */
    public function doTouch(string $disk, string $path, string $given, ?int $at = null): bool { return $this->doPut($disk, $path, $this->doGet($disk, $path) ?? $given, $at); }

    public function doDelete(string $disk, string $path): bool
    {
        unset($this->state['cache'][self::key($disk, $path)]);

        return true;
    }

    /** What Flysystem and rename() do: the destination is overwritten, and has the time of the source; a source that is not there is a failure. */
    public function doMove(string $disk, string $from, string $to): bool
    {
        $file = $this->file($disk, $from);
        if ($file === null) {
            return false;
        }
        $this->save($disk, $to, $file['#file'], $file['at']);
        if ($from !== $to) {
            unset($this->state['cache'][self::key($disk, $from)]);
        }

        return true;
    }

    public function doCopy(string $disk, string $from, string $to): bool
    {
        $file = $this->file($disk, $from);
        if ($file === null) {
            return false;
        }
        $this->save($disk, $to, $file['#file']);

        return true;
    }

    /** @return list<string> the paths of the files under a directory, in order */
    private function paths(string $disk, string $directory): array
    {
        $prefix = self::key($disk, $directory === '' ? '' : rtrim($directory, '/') . '/');
        $found = [];
        foreach (array_keys($this->state['cache']) as $key) {
            if (str_starts_with((string) $key, $prefix) && $this->file($disk, substr((string) $key, strlen("fs:{$disk}:"))) !== null) {
                $found[] = substr((string) $key, strlen("fs:{$disk}:"));
            }
        }
        sort($found);

        return $found;
    }

    /** @return list<string> */
    public function doFiles(string $disk, string $directory, bool $deep): array
    {
        $prefix = $directory === '' ? '' : rtrim($directory, '/') . '/';

        return array_values(array_filter($this->paths($disk, $directory), fn (string $path) => $deep || !str_contains(substr($path, strlen($prefix)), '/')));
    }

    /** @return list<string> */
    public function doDirectories(string $disk, string $directory, bool $deep): array
    {
        $prefix = $directory === '' ? '' : rtrim($directory, '/') . '/';
        $found = [];
        foreach ($this->paths($disk, $directory) as $path) {
            $parts = explode('/', substr($path, strlen($prefix)));
            array_pop($parts);
            for ($i = 1; $i <= count($parts); $i++) {
                $found[$prefix . implode('/', array_slice($parts, 0, $i))] = true;
                if (!$deep) {
                    break;
                }
            }
        }
        $names = array_map('strval', array_keys($found));
        sort($names);

        return $names;
    }

    public function doDirectoryExists(string $disk, string $directory): bool { return $this->paths($disk, $directory) !== [] || $directory === ''; }

    public function doDeleteDirectory(string $disk, string $directory): bool
    {
        foreach ($this->paths($disk, $directory) as $path) {
            unset($this->state['cache'][self::key($disk, $path)]);
        }

        return true;
    }

    /** What Storage::fake() does: the folder of the disk is emptied. */
    public function doClean(string $disk): bool
    {
        foreach (array_keys($this->state['cache']) as $key) {
            if (str_starts_with((string) $key, "fs:{$disk}:")) {
                unset($this->state['cache'][$key]);
            }
        }

        return true;
    }
}
