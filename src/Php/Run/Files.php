<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/**
 * The files of a whole application. Those of the project are read, and never written: what the application writes is
 * in memory. A temporary file, or one that only the framework writes for itself, is of the process that wrote it. All
 * others are of all processes, so what one does with them is a step.
 */
final class Files
{
    public const string FUNCTIONS = 'file_put_contents unlink rename copy mkdir rmdir tempnam touch chmod chown chgrp symlink fileperms fileatime filectime stat is_uploaded_file move_uploaded_file glob md5_file sha1_file hash_file parse_ini_file';
    /** Directories of a project that no request writes to. */
    private const string FIXED = '~^(src|app|vendor|config|templates|translations|migrations|bin|lib|assets|node_modules|routes|resources|lang|database|\.laravel)(/|$)|^\.env|^[^/]+\.(json|lock|xml|php|ya?ml|neon)$|\.(php|phtml|inc|twig|latte|tpl)$~';
    /**
     * What a framework writes for itself, and any request could write again: logs, compiled code and copies of assets.
     * A cache that holds what the application puts in it is not here.
     */
    private const string OWN = '~^(var/(log|tmp)|var/cache/(CompiledContainer|CompiledProxy)\w*\.php|storage/(framework|logs|pail)|bootstrap/cache|(var/|tmp/|writable/)?logs?|writable/debugbar|runtime/(logs?|debug|HTML|URI|CSS|mail)|tmp/cache/(models|persistent|views)|data/cache/((module-)?(config|classmap)-cache\.[^/]*|fastroute\.php[^/]*|wsw\w+)|([\w-]+/)?(web|public|webroot)/assets/(\w+/)?[0-9a-f]{6,8})(/|$)~';

    /** Where a cache of the application may be a file of PHP. What a compiler of templates or services leaves is the same for everybody, and is not one. */
    private const string KEPT_AS_CODE = '~^(var|data|cache|tmp|storage|runtime|writable)/(?!.*(twig|smarty|blade|views?|templates?|compil|prox(y|ies)|container)).*\.php$~i';

    /** When the files were written that the project comes with, and those that only this process sees. */
    public const int GIVEN_AT = 1_767_225_600;

    /** @var array<string, string> the files of this process */
    private array $own = [];
    /** @var array<string, int> the time that touch() gave to some of them */
    private array $times = [];
    /** @var array<string, true> directories that this process made */
    private array $directories = [];
    /** @var array<int, array{string, string, bool}> the path of each open stream that is written, what is already saved of it, and whether it only adds */
    private array $open = [];
    /** @var array<int, string> the path of each open stream */
    private array $paths = [];
    /** @var array<int, array{string, string}> the lock of each open stream that has one */
    private array $locks = [];
    private ?bool $isSymfony = null;
    /** How many temporary files this process made in the cache of the system. */
    private int $made = 0;

    public function __construct(private readonly Interpreter $interpreter)
    {
    }

    public function reset(): void
    {
        [$this->own, $this->times, $this->directories, $this->open, $this->paths, $this->locks, $this->made] = [[], [], [], [], [], [], 0];
    }

    public function copy(): self
    {
        return $this->open === [] && $this->paths === [] && $this->locks === [] ? clone $this : throw new World\NotCopied('an open stream');
    }

    /** The path without `.` and `..`, from the root of the host. */
    public function clean(string $path): string
    {
        $path = str_starts_with($path, 'file://') ? substr($path, 7) : $path;
        if (str_contains($path, '://')) {
            throw $this->interpreter->unsupported("The file {$path} is not modelled");
        }
        $parts = [];
        foreach (explode('/', str_starts_with($path, '/') ? $path : ($this->interpreter->directory ?? $this->interpreter->program->getRoot()) . "/{$path}") as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '.' && $part !== '') {
                $parts[] = $part;
            }
        }
        return '/' . implode('/', $parts);
    }

    /** Its path in the project, or null for one outside of it. */
    private function inProject(string $file): ?string
    {
        foreach (array_unique([$this->interpreter->program->getRoot(), (string) realpath($this->interpreter->program->getRoot())]) as $root) {
            if (str_starts_with("{$file}/", "{$root}/")) {
                return substr($file, strlen($root) + 1);
            }
        }
        return null;
    }

    private function isOwn(string $file): bool
    {
        $inside = $this->inProject($file);
        if ($inside !== null && $this->isCache($file)) {
            return true;
        }
        return $inside === null ? preg_match('~^/(tmp|dev|etc|proc|sys|usr|bin|root|\.[^/]+|home/[^/]+/\.[^/]+)(/|$)~', $file) === 1 : preg_match(self::OWN, $inside) === 1;
    }

    private function isShared(string $file): bool
    {
        $inside = $this->inProject($file);
        return !$this->isOwn($file) && $inside !== '' && ($inside === null || preg_match(self::FIXED, $inside) !== 1 || preg_match(self::KEPT_AS_CODE, $inside) === 1);
    }

    /** @param list<mixed> $arguments */
    private function ask(string $command, string $file, array $arguments = [], bool $isRead = false): mixed
    {
        return $this->interpreter->ask($isRead ? 'file_read' : 'file', [$command, ['', $this->inProject($file) ?? $file, ...$arguments]]);
    }

    public function get(string $path): ?string
    {
        $file = $this->clean($path);
        $own = $this->getWritten($path);
        if ($own !== null) {
            return $own;
        }
        $text = $this->isShared($file) ? $this->ask('get', $file, [], true) : null;
        return $text ?? $this->getGiven($file);
    }

    /** What this process wrote, or what another one left in the cache of the system. */
    public function getWritten(string $path): ?string
    {
        $file = $this->clean($path);
        if (!isset($this->own[$file]) && $this->isCache($file) && $this->getGivenKind($file) === null) {
            $kept = $this->interpreter->findKept("file:{$file}");
            if ($kept !== null) {
                $this->own[$file] = $kept[0];
            }
        }
        return $this->own[$file] ?? null;
    }

    /** The cache of the system of Symfony. Any other application has files of its own there. */
    private function isCache(string $file): bool
    {
        if (!str_starts_with($this->inProject($file) ?? '', 'var/cache/')) {
            return false;
        }
        return $this->isSymfony ??= is_dir($this->interpreter->program->getRoot() . '/vendor/symfony/http-kernel');
    }

    /** The code that a process wrote, for `include`. */
    public function getCode(string $path): ?string
    {
        return $this->getWritten($path) ?? ($this->isShared($this->clean($path)) ? $this->get($path) : null);
    }

    /** What the project has there. A secret is not read. */
    private function getGiven(string $file): ?string
    {
        return $this->inProject($file) !== null && !str_starts_with(basename($file), '.env') && is_file($file) ? (string) file_get_contents($file) : null;
    }

    public function has(string $path): bool
    {
        $file = $this->clean($path);
        return $this->getWritten($path) !== null || $this->getGivenKind($file) === 'file' || ($this->isShared($file) && $this->ask('exists', $file, [], true));
    }

    /** The whole path of what a process made, or null when there is nothing. */
    public function findReal(string $path): ?string
    {
        return $this->has($path) || $this->hasDirectory($path) ? $this->clean($path) : null;
    }

    /** When it was written, or what touch() said. */
    public function getTime(string $path): int|false
    {
        $file = $this->clean($path);
        if ($this->getWritten($path) !== null) {
            return $this->times[$file] ?? self::GIVEN_AT;
        }
        $time = $this->isShared($file) ? $this->ask('time', $file, [], true) : null;
        return $time ?? ($this->getGivenKind($file) !== null || $this->hasDirectory($path) ? self::GIVEN_AT : $this->fail("filemtime(): stat failed for {$path}"));
    }

    private function touch(string $path, ?int $at): void
    {
        $file = $this->clean($path);
        if ($this->isShared($file)) {
            $this->ask('touch', $file, [$this->getGiven($file) ?? '', $at]);
            return;
        }
        $this->has($path) || $this->put($path, '');
        if ($at !== null) {
            $this->times[$file] = $at;
        }
    }

    private function getGivenKind(string $file): ?string
    {
        // Some tests look for .env.testing before they do anything else.
        return $this->inProject($file) === null || (str_starts_with(basename($file), '.env') && !$this->interpreter->isArranging) ? null : (is_file($file) ? 'file' : (is_dir($file) ? 'directory' : null));
    }

    public function hasDirectory(string $path): bool
    {
        $file = $this->clean($path);
        if (isset($this->directories[$file]) || in_array($file, ['/', '/tmp'], true) || $this->getGivenKind($file) === 'directory') {
            return true;
        }
        foreach ($this->own as $other => $_) {
            if (str_starts_with($other, "{$file}/")) {
                return true;
            }
        }
        return $this->isShared($file) && $this->ask('directoryExists', $file, [], true);
    }

    /** @return list<string>|false the names in a directory, with those that this process and others made */
    public function list(string $path, int $order): array|false
    {
        $directory = $this->clean($path);
        if (!$this->hasDirectory($path)) {
            $this->interpreter->warn("scandir({$path}): Failed to open directory: No such file or directory");
            $this->interpreter->warn('scandir(): (errno 2): No such file or directory');
            return false;
        }
        $names = $this->getGivenKind($directory) === 'directory' ? scandir($directory) ?: [] : ['.', '..'];
        foreach ([...array_keys($this->own), ...array_keys($this->directories)] as $other) {
            if (str_starts_with((string) $other, "{$directory}/")) {
                $names[] = explode('/', substr((string) $other, strlen($directory) + 1))[0];
            }
        }
        if ($this->isShared($directory)) {
            foreach (['files', 'directories'] as $kind) {
                array_push($names, ...array_map(basename(...), $this->ask($kind, $directory, [false], true)));
            }
        }
        $names = array_values(array_unique($names));
        $order === SCANDIR_SORT_DESCENDING ? rsort($names) : sort($names);
        return $names;
    }

    /** @param int|null $at the time of the file that was moved there */
    public function put(string $path, string $text, ?int $at = null): void
    {
        $file = $this->clean($path);
        if (!$this->isShared($file)) {
            $this->own[$file] = $text;
            unset($this->times[$file]);
            if ($at !== null) {
                $this->times[$file] = $at;
            }
            if ($this->isCache($file)) {
                $this->interpreter->keep("file:{$file}", $text);
            }
        } else {
            $this->ask('put', $file, $at === null ? [$text] : [$text, $at]);
        }
    }

    private function remove(string $path): bool
    {
        $file = $this->clean($path);
        if (isset($this->own[$file])) {
            unset($this->own[$file], $this->times[$file]);
            return true;
        }
        if ($this->isShared($file) && $this->ask('delete', $file)) {
            return true;
        }
        if ($this->getGivenKind($file) !== null) {
            throw $this->interpreter->unsupported('Deleting a file that the project comes with is not modelled: ' . $this->inProject($file));
        }
        return false;
    }

    /** A stream in memory with what the file has, which is saved when it is written. */
    public function open(string $path, string $mode): mixed
    {
        $kind = $mode[0] ?? '';
        $file = $this->clean($path);
        // Only one process can make a file that must not be there.
        $isMade = $kind === 'x' && $this->isShared($file) && $this->getGivenKind($file) === null && $this->ask('create', $file);
        $text = $kind === 'w' || $isMade ? null : $this->get($path);
        if (($kind === 'r' && $text === null) || ($kind === 'x' && $text !== null)) {
            $this->interpreter->warn("fopen({$path}): Failed to open stream: " . ($kind === 'r' ? 'No such file or directory' : 'File exists'));
            return false;
        }
        $stream = fopen('php://memory', 'w+');
        fwrite($stream, $text ?? '');
        if ($kind !== 'a') {
            rewind($stream);
        }
        $this->paths[get_resource_id($stream)] = $path;
        if ($kind !== 'r' || str_contains($mode, '+')) {
            $this->open[get_resource_id($stream)] = [$path, $text ?? '', $kind === 'a'];
            if ($kind === 'w') {
                $this->put($path, '');
            } elseif ($text === null && !$isMade) {
                // Another process may have made it meanwhile.
                $this->append($path, '');
            }
        }
        return $stream;
    }

    /** What nobody writes between its reading and its end: PHP adds to a file at once. */
    private function append(string $path, string $text): void
    {
        $file = $this->clean($path);
        $this->isShared($file) ? $this->ask('add', $file, [$text, $this->getGiven($file) ?? '']) : $this->put($path, ($this->get($path) ?? '') . $text);
    }

    /** What flock() does with a file that other processes see, or null for one that they do not. A shared lock is as one for writing. */
    public function lock(mixed $stream, int $how): ?bool
    {
        $id = get_resource_id($stream);
        $path = $this->paths[$id] ?? null;
        if ($path === null || !$this->isShared($this->clean($path))) {
            return null;
        }
        $name = 'flock:' . ($this->inProject($this->clean($path)) ?? $this->clean($path));
        if (($how & 3) === LOCK_UN) {
            $this->leave($id, true);
            return true;
        }
        if (isset($this->locks[$id])) {
            return true;
        }
        $token = $this->interpreter->natives->call('tlaphp\\token', [], false);
        if ($this->interpreter->ask(($how & LOCK_NB) !== 0 ? 'lock_get' : 'lock_wait', [$name, $token, null, true]) !== true) {
            return false;
        }
        $this->locks[$id] = [$name, $token];
        // What it reads from now on is what the file has now.
        $text = $this->get($path) ?? '';
        $at = (int) ftell($stream);
        ftruncate($stream, 0);
        rewind($stream);
        fwrite($stream, $text);
        fseek($stream, min($at, strlen($text)));
        if (isset($this->open[$id])) {
            $this->open[$id][1] = $text;
        }
        return true;
    }

    /** Closing a file gives its lock back. */
    private function leave(int $id, bool $isOpen = false): void
    {
        if (isset($this->locks[$id])) {
            $this->interpreter->ask('lock_release', [...$this->locks[$id], '']);
            unset($this->locks[$id]);
        }
        if (!$isOpen) {
            unset($this->paths[$id], $this->open[$id]);
        }
    }

    /** Saves what was written to a stream: PHP writes at once, so what others see is the file after each fwrite(). */
    public function save(mixed $stream, bool $isLast = false): void
    {
        $id = get_resource_id($stream);
        if (!isset($this->open[$id])) {
            $isLast ? $this->leave($id) : null;
            return;
        }
        $at = ftell($stream);
        $text = (string) stream_get_contents($stream, -1, 0);
        fseek($stream, (int) $at);
        if ($text !== $this->open[$id][1]) {
            [$path, $before, $isAppended] = $this->open[$id];
            $this->open[$id][1] = $text;
            $isAppended && str_starts_with($text, $before) ? $this->append($path, substr($text, strlen($before))) : $this->put($path, $text);
        }
        if ($isLast) {
            $this->leave($id);
        }
    }

    /** @param list<mixed> $a */
    public function call(string $name, array $a): mixed
    {
        switch ($name) {
            case 'file_put_contents':
                $text = is_array($a[1]) ? implode('', array_map(strval(...), $a[1])) : (is_resource($a[1]) ? (string) stream_get_contents($a[1]) : ($a[1] instanceof Obj ? $this->interpreter->toString($a[1]) : (string) $a[1]));
                if (!$this->hasDirectory(dirname($a[0])) && !$this->isShared($this->clean($a[0]))) {
                    $this->interpreter->warn("file_put_contents({$a[0]}): Failed to open stream: No such file or directory");
                    return false;
                }
                ($a[2] ?? 0) & FILE_APPEND ? $this->append($a[0], $text) : $this->put($a[0], $text);
                return strlen($text);
            case 'unlink':
                return $this->remove($a[0]) ?: $this->fail("unlink({$a[0]}): No such file or directory");
            case 'rename':
            case 'move_uploaded_file':
            case 'copy':
                [$from, $to] = [$this->clean($a[0]), $this->clean($a[1])];
                // In one step: nobody sees both of them, or none.
                if ($name !== 'copy' && $this->isShared($from) && $this->isShared($to) && $this->ask('move', $from, [$this->inProject($to) ?? $to])) {
                    return true;
                }
                $text = $this->get($a[0]);
                if ($text === null) {
                    return $this->fail("{$name}({$a[0]}" . ($name === 'copy' ? '): Failed to open stream' : ",{$a[1]})") . ': No such file or directory');
                }
                $this->put($a[1], $text, $name === 'copy' ? null : $this->times[$from] ?? null);
                if ($name !== 'copy') {
                    $this->remove($a[0]);
                }
                return true;
            case 'mkdir':
                if ($this->hasDirectory($a[0])) {
                    return $this->fail('mkdir(): File exists');
                }
                $this->directories[$this->clean($a[0])] = true;
                return true;
            case 'rmdir':
                unset($this->directories[$this->clean($a[0])]);
                return true;
            case 'tempnam':
                // In the directory for temporary files when there is no such one.
                $file = ($this->hasDirectory($a[0] ?? '') ? rtrim($this->clean($a[0]), '/') : '/tmp') . '/' . ($a[1] ?? '');
                // A template is compiled the first time only. When the process runs again, its random values have to be the same as then.
                $file .= $this->isCache($file) ? substr(md5("{$this->interpreter->natives->seed} file " . ++$this->made), 0, 6) : $this->interpreter->natives->makeName(6);
                $this->put($file, '');
                return $file;
            case 'touch':
                $this->touch($a[0], $a[1] ?? null);
                return true;
            case 'chmod':
            case 'chown':
            case 'chgrp':
                return $this->has($a[0]) || $this->hasDirectory($a[0]);
            case 'fileperms':
                return $this->hasDirectory($a[0]) ? 0o40755 : ($this->has($a[0]) ? 0o100644 : false);
            case 'fileatime':
            case 'filectime':
                return $this->has($a[0]) || $this->hasDirectory($a[0]) ? 1_767_225_600 : false;
            case 'glob':
                if (Glob::hasBraces($a[1] ?? 0) && preg_match('/^(.*?)\{([^{}]*)\}(.*)$/s', $a[0], $match) === 1) {
                    $all = [];
                    foreach (explode(',', $match[2]) as $one) {
                        array_push($all, ...$this->call('glob', [$match[1] . $one . $match[3], $a[1]]));
                    }
                    return array_values(array_unique($all));
                }
                $pattern = $this->clean($a[0]);
                if ($this->isShared($pattern)) {
                    return $this->search($a[0], $pattern, $a[1] ?? 0);
                }
                $found = $this->inProject($pattern) === null ? [] : (glob($pattern, $a[1] ?? 0) ?: []);
                foreach ((($a[1] ?? 0) & GLOB_ONLYDIR) !== 0 ? [] : array_keys($this->own) as $file) {
                    if (fnmatch($pattern, $file, FNM_PATHNAME | FNM_PERIOD) && !in_array($file, $found, true)) {
                        $found[] = $file;
                    }
                }
                sort($found);
                return $found;
            case 'is_uploaded_file':
                return isset($this->own[$this->clean($a[0])]);
            case 'md5_file':
            case 'sha1_file':
            case 'hash_file':
                $text = $this->get($name === 'hash_file' ? $a[1] : $a[0]);
                return $text === null ? $this->fail("{$name}(): Failed to open stream: No such file or directory") : ($name === 'hash_file' ? hash($a[0], $text, $a[2] ?? false) : hash($name === 'md5_file' ? 'md5' : 'sha1', $text, $a[1] ?? false));
            case 'parse_ini_file':
                $text = $this->get($a[0]);
                return $text === null ? $this->fail("parse_ini_file({$a[0]}): Failed to open stream: No such file or directory") : parse_ini_string($text, $a[1] ?? false, $a[2] ?? INI_SCANNER_NORMAL);
        }
        throw $this->interpreter->unsupported("{$name}() is not modelled");
    }

    /**
     * `glob()` where other processes write too: each directory is read when its names are needed, as PHP does.
     *
     * @return list<string>
     */
    private function search(string $given, string $pattern, int $flags): array
    {
        if (strpbrk(explode('/', $this->inProject($pattern) ?? substr($pattern, 1))[0], '*?[\\') !== false) {
            throw $this->interpreter->unsupported("glob('{$given}') of files that all processes share, in the directory of the project itself, is not modelled");
        }
        $found = [''];
        $isListed = true;
        foreach (explode('/', substr($pattern, 1)) as $part) {
            $next = [];
            $isListed = strpbrk($part, '*?[\\') !== false;
            foreach ($found as $directory) {
                if (!$isListed) {
                    $next[] = "{$directory}/{$part}";
                } elseif ($this->hasDirectory($directory)) {
                    foreach ($this->list($directory, SCANDIR_SORT_ASCENDING) ?: [] as $name) {
                        if ($name !== '.' && $name !== '..' && fnmatch($part, $name, FNM_PERIOD)) {
                            $next[] = "{$directory}/{$name}";
                        }
                    }
                }
            }
            $found = $next;
        }
        $names = [];
        foreach ($found as $file) {
            $isDirectory = ($flags & (GLOB_ONLYDIR | GLOB_MARK)) !== 0 && $this->hasDirectory($file);
            if ($isDirectory || (($flags & GLOB_ONLYDIR) === 0 && ($isListed || $this->has($file) || $this->hasDirectory($file)))) {
                $names[] = $file . ($isDirectory && ($flags & GLOB_MARK) !== 0 ? '/' : '');
            }
        }
        return $names === [] && ($flags & GLOB_NOCHECK) !== 0 ? [$given] : $names;
    }

    private function fail(string $message): bool
    {
        $this->interpreter->warn($message);
        return false;
    }
}
