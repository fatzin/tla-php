<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/**
 * The files of a program on the command line. They live in a directory that is made for the run and removed after it:
 * PHP's own functions do the work there, so that times, permissions, links, locks and messages are those of PHP.
 *
 * To the program that directory is the root of the machine. Every path it gives is followed here, link by link, before
 * the host sees it, so that `..` and links end where they would end if there was nothing above that root. The files that
 * the program comes with are copied into it when they are first looked at, and never written where they are.
 */
final class Disk
{
    /** The functions that open a file, by the arguments that name one. PHP cleans these paths before it follows them. */
    private const array OPENS = ['fopen' => [0], 'get_meta_tags' => [0], 'file_get_contents' => [0], 'file' => [0], 'readfile' => [0], 'file_put_contents' => [0], 'copy' => [0, 1], 'md5_file' => [0], 'sha1_file' => [0], 'hash_file' => [1], 'hash_hmac_file' => [1], 'parse_ini_file' => [0], 'highlight_file' => [0], 'show_source' => [0], 'php_strip_whitespace' => [0], 'getimagesize' => [0], 'iptcembed' => [1], 'gzopen' => [0], 'gzfile' => [0], 'readgzfile' => [0], 'hash_update_file' => [1]];
    /** Those that ask about, or change, what a path leads to. */
    private const array FOLLOWS = ['file_exists' => [0], 'is_file' => [0], 'is_dir' => [0], 'is_readable' => [0], 'is_writable' => [0], 'is_writeable' => [0], 'is_executable' => [0], 'filesize' => [0], 'filemtime' => [0], 'fileatime' => [0], 'filectime' => [0], 'fileperms' => [0], 'fileinode' => [0], 'fileowner' => [0], 'filegroup' => [0], 'stat' => [0], 'ftok' => [0], 'touch' => [0], 'chmod' => [0], 'chown' => [0], 'chgrp' => [0], 'disk_free_space' => [0], 'diskfreespace' => [0], 'disk_total_space' => [0]];
    /** Those that take a link for what it is. */
    private const array TAKES = ['lstat' => [0], 'is_link' => [0], 'filetype' => [0], 'readlink' => [0], 'linkinfo' => [0], 'unlink' => [0], 'rename' => [0, 1], 'mkdir' => [0], 'rmdir' => [0], 'link' => [0, 1], 'posix_mkfifo' => [0], 'lchown' => [0], 'lchgrp' => [0]];
    /** The argument that says whether to look in the include_path, and the bit of it when it has others. */
    private const array SEARCHES = ['fopen' => [2, 1], 'get_meta_tags' => [1, 1], 'file_get_contents' => [1, 1], 'readfile' => [1, 1], 'file' => [1, FILE_USE_INCLUDE_PATH], 'file_put_contents' => [2, FILE_USE_INCLUDE_PATH], 'gzopen' => [2, 1], 'gzfile' => [1, 1], 'readgzfile' => [1, 1]];
    /** Those that take a stream, or nothing outside of memory. */
    private const string STREAMS = 'hash_update_stream fclose fread fwrite fputs fgets fgetc feof ftell fseek rewind ftruncate fflush fsync fdatasync fstat fgetcsv fputcsv fpassthru fscanf fprintf vfprintf flock stream_get_contents stream_get_line stream_get_meta_data socket_get_status stream_copy_to_stream stream_set_blocking socket_set_blocking stream_set_timeout socket_set_timeout stream_set_write_buffer set_file_buffer stream_set_read_buffer stream_set_chunk_size stream_is_local stream_isatty posix_isatty stream_supports_lock stream_select stream_socket_pair stream_socket_shutdown stream_context_create stream_context_get_default stream_context_set_default stream_context_get_options stream_context_set_option stream_context_set_options stream_context_get_params stream_context_set_params get_resource_type get_resource_id readdir closedir rewinddir stream_filter_append stream_filter_prepend stream_filter_remove stream_filter_register stream_get_filters stream_bucket_make_writeable stream_bucket_append stream_bucket_prepend stream_bucket_new stream_get_wrappers stream_wrapper_register stream_register_wrapper stream_wrapper_unregister stream_wrapper_restore stream_get_transports clearstatcache realpath_cache_get realpath_cache_size umask gzread gzwrite gzputs gzgets gzgetc gzeof gzclose gzrewind gzseek gztell gzpassthru';
    private const string OTHERS = 'opendir dir scandir realpath tempnam tmpfile glob chdir getcwd sys_get_temp_dir symlink stream_resolve_include_path is_uploaded_file move_uploaded_file get_resources getlastmod getmyinode getmyuid getmygid';
    /** Files of the system that hold nothing and give nothing away. */
    private const array DEVICES = ['/dev/null', '/dev/zero', '/dev/full', '/dev/random', '/dev/urandom'];
    private const array CHANGES = ['touch', 'chmod', 'chown', 'chgrp', 'lchown', 'lchgrp', 'unlink', 'rename', 'mkdir', 'rmdir', 'link', 'posix_mkfifo'];
    private const array WRAPPERS = ['https', 'ftps', 'compress.zlib', 'php', 'file', 'glob', 'data', 'http', 'ftp', 'phar'];

    /** @var array<int, array{self, string}> what each protocol of the host that starts with `tlaphp.` stands for */
    private static array $protocols = [];
    /** @var array<int, array{\WeakReference<self>, string}> the same for filters, which the host never forgets */
    private static array $filters = [];
    private static int $count = 0;

    private ?string $base = null;
    /** What the program sees as `/`. */
    private string $root; // without a value until start(), so that no path can begin at the root of the machine
    /** @var list<string> directories whose files the program comes with */
    private array $sources = [];
    /** @var array<string, true> what was there and the program removed */
    private array $gone = [];
    /** @var array<string, true> directories whose files are all copied */
    private array $listed = [];
    /** @var array<int, string> links whose target would lead out of the root, by their inode, as the program wrote them */
    private array $targets = [];
    /** @var array<int, array<string, mixed>> what stream_get_meta_data() says of a stream and the host does not */
    private array $facts = [];
    /** @var array<int, true> streams that are directories */
    private array $directories = [];
    /** Whether a file of a protocol of the program is being included, which may not lead to one from elsewhere. */
    private bool $isIncluding = false;
    /** @var array<int, true> streams of objects, which only these may close */
    private array $held = [];
    /** @var array<int, string> files that go when they are closed */
    private array $temporary = [];
    /** @var array<string, array{string, string}> the class and the protocol of the host for each protocol of the program */
    private array $wrappers = [];
    /** @var array<string, true> protocols of PHP that the program turned off */
    private array $removed = [];
    /** @var array<string, string> the name on the host of each filter of the program */
    private array $userFilters = [];
    /** @var array<int, mixed> who is told how a stream gets on, by its context */
    private array $notified = [];
    /** @var array<string, string> what the program calls the paths of this call */
    private array $given = [];
    private string $function = '';
    /** Which function the program called, when another one does the work. */
    private ?string $calledAs = null;
    /** The class of the exceptions that warnings are, for the classes of PHP that throw them. */
    private ?string $throws = null;
    private ?int $mask = null;
    private string $failure = '';
    /** Whether a path goes on after a file, which is another failure than that nothing is there. */
    private bool $isPastFile = false;
    /** Whether it was open_basedir that kept the program from a path. */
    private bool $isDenied = false;
    /** Whether all was said about why a path leads to nothing. */
    private bool $isTold = false;
    public bool $isOver = false;
    /** Whether the host is asked about a stream, and not by the program. */
    public bool $isAsking = false;
    /** What to throw as soon as the host has said all it says about it. */
    public ?\Throwable $thrown = null;
    /** Whether what the program left open is being closed. */
    public bool $isEnding = false;

    private readonly Network $network;

    public function __construct(private readonly Interpreter $interpreter)
    {
        $this->network = new Network($interpreter, $this);
    }

    public function __destruct()
    {
        $this->close();
    }

    /** @return list<string> */
    public static function getFunctions(): array
    {
        return [...array_keys(self::OPENS + self::FOLLOWS + self::TAKES), ...explode(' ', self::STREAMS), ...explode(' ', self::OTHERS)];
    }

    /** @var array<string, int>|null */
    private static ?array $functions = null;

    public static function has(string $name): bool
    {
        self::$functions ??= array_flip(self::getFunctions());
        return isset(self::$functions[$name]) || Network::has($name) || Processes::has($name);
    }

    // The directory of the run

    private function start(): void
    {
        if ($this->base !== null) {
            return;
        }
        $home = (string) realpath($this->interpreter->diskHome ?? sys_get_temp_dir());
        $base = $home . '/tla-' . bin2hex(random_bytes(5));
        $mask = umask(0o022);
        if (!mkdir($base, 0o700)) {
            throw $this->interpreter->unsupported("No directory for the files of the program can be made in {$home}");
        }
        $this->base = $base;
        $this->root = "{$base}/d";
        mkdir($this->root);
        mkdir("{$this->root}/tmp");
        chmod("{$this->root}/tmp", 0o1777);
        file_put_contents("{$base}/input", $this->interpreter->natives->input);
        file_put_contents("{$base}/stdin", $this->interpreter->standardInput);
        $program = $this->interpreter->program;
        $main = $program->getMainFile();
        mkdir("{$this->root}/etc");
        file_put_contents("{$this->root}/etc/passwd", "root:x:0:0:root:/root:/bin/sh\n");
        $services = array_filter(array_map(static fn (string $name) => getservbyname($name, 'tcp'), ['ftp' => 'ftp', 'ssh' => 'ssh', 'smtp' => 'smtp', 'http' => 'http', 'https' => 'https']));
        if ($services !== []) {
            file_put_contents("{$this->root}/etc/services", implode('', array_map(static fn (string $name, int $port) => "{$name}\t{$port}/tcp\n", array_keys($services), $services)));
        }
        $this->sources = array_values(array_unique([$program->getRoot(), dirname($main), ...$this->interpreter->readable]));
        foreach ([...$this->sources, $this->getDirectory()] as $directory) {
            is_dir($this->root . $directory) || mkdir($this->root . $directory, 0o755, true);
        }
        if (!is_file($main)) {
            file_put_contents($this->root . $main, (string) $program->getText($main));
        }
        umask($mask);
    }

    /** Ends what the program left open, the last one first, as PHP does. */
    public function end(): void
    {
        $this->isEnding = true;
        foreach (array_reverse($this->base === null && $this->facts === [] ? [] : get_resources('stream'), true) as $id => $stream) {
            if (isset($this->facts[$id])) {
                isset($this->directories[$id]) ? closedir($stream) : fclose($stream);
            }
        }
    }

    /** Removes the directory, and all that the host knows of the program. */
    public function close(): void
    {
        $this->isOver = true;
        foreach (self::$protocols as $number => [$disk, $protocol]) {
            if ($disk === $this) {
                stream_wrapper_unregister($protocol);
                unset(self::$protocols[$number]);
            }
        }
        if ($this->mask !== null) {
            umask($this->mask);
            $this->mask = null;
        }
        if ($this->base !== null) {
            self::remove($this->base);
            $this->base = null;
        }
    }

    /** Never follows a link. */
    public static function remove(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            @unlink($path);
            return;
        }
        @chmod($path, 0o700);
        foreach (@scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                self::remove("{$path}/{$name}");
            }
        }
        @rmdir($path);
    }

    private function getDirectory(): string
    {
        return $this->interpreter->directory ?? $this->interpreter->program->getRoot();
    }

    // Paths

    /** A path without `.` and `..`, from the root. */
    public function clean(string $path): string
    {
        $parts = [];
        foreach (explode('/', str_starts_with($path, '/') ? $path : "{$this->getDirectory()}/{$path}") as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '.' && $part !== '') {
                $parts[] = $part;
            }
        }
        return '/' . implode('/', $parts);
    }

    /** Where a link leads, true for what is no link, and null when there is nothing. */
    private function probe(string $host): string|true|null
    {
        $this->failure = '';
        $target = readlink($host);
        if (!is_string($target)) {
            return str_ends_with($this->failure, 'Invalid argument') ? true : null;
        }
        $written = $this->targets[lstat($host)['ino'] ?? 0] ?? null;
        return $written === null ? $target : (str_starts_with($written, '/') ? $this->root : '') . $written;
    }

    /**
     * Where a path is on the host. No part of what this returns is a link, except the last one when that is not followed.
     * What does not exist is where it would be.
     */
    private function locate(string $path, bool $follows = true): string
    {
        $this->start();
        $path = str_starts_with($path, '/') ? $path : "{$this->getDirectory()}/{$path}";
        $end = preg_match('~/\.?$~', $path) === 1 ? '/' : '';
        // Most paths have no link in them.
        $clean = str_contains($path, '..') ? '/' : $this->clean($path);
        $parent = dirname($clean);
        $isPlain = $parent !== '/' && realpath($this->root . $parent) === $this->root . $parent;
        if ($isPlain && realpath($this->root . $clean) === $this->root . $clean) {
            return $end !== '' && !is_dir($this->root . $clean) ? $this->getPastFile() : $this->root . $clean . $end;
        }
        $at = $isPlain ? $parent : '';
        $left = $isPlain ? [basename($clean)] : array_reverse(explode('/', $path));
        $links = 0;
        set_error_handler(function (int $level, string $message): bool {
            $this->failure = $message;
            return true;
        });
        try {
            while ($left !== []) {
                $part = array_pop($left);
                if ($part === '' || $part === '.') {
                    continue;
                }
                if ($part === '..') {
                    if ($this->probe("{$this->root}{$at}/.") !== true) {
                        return $this->name("{$at}/_", $left) . $end; // it is no directory that one can leave
                    }
                    $at = $at === '' ? '' : substr($at, 0, (int) strrpos($at, '/'));
                    continue;
                }
                $next = "{$at}/{$part}";
                $found = $this->probe($this->root . $next);
                if ($found === null && $this->bring($next)) {
                    $found = true;
                }
                if ($found === null) {
                    return $at !== '' && !is_dir($this->root . $at) && file_exists($this->root . $at) ? $this->getPastFile() : $this->name($next, $left) . $end;
                }
                if ($found === true) {
                    $at = $next;
                    continue;
                }
                if (!$follows && $end === '' && array_diff($left, ['', '.']) === []) {
                    return $this->root . $next;
                }
                if (++$links > 40) {
                    // Follows itself for ever, as a chain of links does that is too long.
                    is_link("{$this->findBase()}/loop") || symlink("{$this->findBase()}/loop", "{$this->findBase()}/loop");
                    return "{$this->findBase()}/loop";
                }
                if (str_starts_with($found, '/')) {
                    $at = '';
                    $found = $this->base !== null && str_starts_with("{$found}/", "{$this->root}/") ? substr($found, strlen($this->root)) : '/_';
                }
                array_push($left, ...array_reverse(explode('/', $found)));
            }
        } finally {
            restore_error_handler();
        }
        return $end !== '' && $at !== '' && !is_dir($this->root . $at) ? $this->getPastFile() : $this->root . $at . $end;
    }

    /** Nothing can be there. */
    private function getPastFile(): string
    {
        $this->isPastFile = true;
        return "{$this->findBase()}/none/none";
    }

    /**
     * What comes after a part that does not exist cannot be followed, and may not climb.
     *
     * @param list<string> $left
     */
    private function name(string $at, array $left): string
    {
        foreach (array_reverse($left) as $part) {
            $at .= $part === '' || $part === '.' ? '' : '/' . ($part === '..' ? '_' : $part);
        }
        return $this->root . $at;
    }

    /** The file that getprotobyname() reads, with what PHP answers; the one of the machine is not read. */
    private function writeProtocols(string $path): bool
    {
        $text = '';
        for ($number = 0; $number < 256; $number++) {
            $name = getprotobynumber($number);
            $text .= $name === false ? '' : "{$name}\t{$number}\t" . strtoupper($name) . "\n";
        }
        is_dir($this->root . dirname($path)) || mkdir($this->root . dirname($path), 0o755, true);
        return file_put_contents($this->root . $path, $text) !== false;
    }

    /** Copies what the program comes with, when it has something with this path. */
    private function bring(string $path): bool
    {
        if ($path === '/etc/protocols' && !isset($this->gone[$path])) {
            return $this->writeProtocols($path);
        }
        $isInside = false;
        foreach ($this->sources as $source) {
            $isInside = $isInside || str_starts_with($path, "{$source}/");
        }
        if (!$isInside || str_starts_with(basename($path), '.env') || str_starts_with("{$path}/", "{$this->findBase()}/")) {
            return false;
        }
        for ($at = $path; $at !== '/' && $at !== ''; $at = dirname($at)) {
            if (isset($this->gone[$at])) {
                return false;
            }
        }
        // A link counts only when what it leads to is part of the program too.
        $real = realpath($path);
        if ($real === false || ($real !== $path && (str_starts_with(basename($real), '.env') || array_filter($this->sources, static fn (string $source) => str_starts_with($real, "{$source}/")) === []))) {
            return false;
        }
        $mask = umask(0);
        $isDone = is_dir($real) ? mkdir($this->root . $path, 0o755) : is_file($real) && is_readable($real) && copy($real, $this->root . $path) && chmod($this->root . $path, fileperms($real) & 0o777 | 0o600);
        umask($mask);
        $isDone && touch($this->root . $path, (int) filemtime($real));
        return $isDone;
    }

    /** Copies all that the program comes with in a directory of the host, so that it can be listed. */
    private function list(string $host, int $depth = 0): void
    {
        $path = $this->base === null ? null : $this->show(rtrim($host, '/'));
        if ($path === null || !str_starts_with($host, "{$this->root}/") || (isset($this->listed[$path]) && $depth === 0) || !is_dir($host)) {
            return;
        }
        $isListed = isset($this->listed[$path]);
        $this->listed[$path] = true;
        $isSource = array_filter($this->sources, static fn (string $source) => str_starts_with("{$path}/", "{$source}/")) !== [];
        $names = !$isListed && $isSource && is_dir($path) ? scandir($path) ?: [] : [];
        $time = (int) filemtime($host);
        foreach (array_diff($names, ['.', '..', '.git']) as $name) {
            file_exists("{$this->root}{$path}/{$name}") || is_link("{$this->root}{$path}/{$name}") || $this->bring("{$path}/{$name}");
        }
        $names === [] || @touch($host, $time);
        foreach ($depth > 0 ? scandir($host) ?: [] : [] as $name) {
            if ($name !== '.' && $name !== '..' && !is_link("{$host}/{$name}") && is_dir("{$host}/{$name}")) {
                $this->list(rtrim($host, '/') . "/{$name}", $depth - 1);
            }
        }
    }

    /** What the program calls something that the host says, in a message or as a path. */
    public function show(string $text): string
    {
        if ($this->given !== []) {
            $text = strtr($text, $this->given);
        }
        if ($this->base !== null && str_contains($text, $this->base)) {
            $text = $text === $this->root ? '/' : str_replace($this->root, '', $text);
        }
        if ($this->isPastFile && !str_contains($text, 'Failed to open stream: ')) {
            $text = str_replace(['No such file or directory', '(errno 2)'], ['Not a directory', '(errno 20)'], $text);
        }
        $text = str_replace(SeekingStream::class, UserStream::class, $text);
        if (UserStream::$isBroken && str_contains($text, UserStream::class)) {
            $text = (string) preg_replace('/"[^"]*" call failed$/', 'operation failed', $text);
        }
        $text = str_replace('Unable to locate filter "tlaphp.', 'Unable to create or locate filter "tlaphp.', $text);
        $text = (string) preg_replace('~(?<![\w.])tlaphp\.\d+\.(file://=)?~', '', $text);
        if ($this->calledAs !== null && str_starts_with($text, "{$this->function}(")) {
            $text = $this->calledAs . substr($text, strlen($this->function));
        }
        if ($this->thrown !== null && preg_match('/^(include|require)(_once)?\(/', $text) === 1) {
            $function = $this->interpreter->current?->function;
            $name = $function?->name ?? '';
            $text = ($name === '' ? 'main' : ($function->class === null ? '' : "{$function->class->name}::") . $name) . strstr($text, '(');
        }
        if (str_contains($text, UserStream::class)) {
            $text = UserStream::$lacks !== null && str_contains($text, UserStream::$lacks . '" call failed')
                ? str_replace(UserStream::$lacks . '" call failed', UserStream::$lacks . '" is not implemented!', $text)
                : $text;
            $text = str_replace(UserStream::class, UserStream::$last, $text);
        }
        return $text;
    }

    /** The protocol that a path names, in lower case, or null for a path of a file. */
    private static function findProtocol(string $path): ?string
    {
        return preg_match('~^([a-z0-9+.-]{2,})://|^(data):~i', $path, $match) === 1 ? strtolower($match[2] ?? $match[1]) : null;
    }

    /**
     * The path to give to the host for one that the program gave, or null when nothing can be there, which was told.
     *
     * @param string $how open, follow, take, or list
     */
    private function translate(string $path, string $how, string $mode = 'r'): ?string
    {
        if (str_contains($path, "\0")) {
            return "\0"; // PHP refuses it, whatever else is in it
        }
        if ($path === '' && ($how !== 'take' || in_array($this->function, ['lstat', 'is_link', 'filetype'], true))) {
            return '';
        }
        $this->start();
        $this->isDenied = false;
        if ($path === '') {
            $this->given["{$this->findBase()}/none/none"] = '';
            return "{$this->findBase()}/none/none";
        }
        $host = $this->translateAny($path, $how, $mode);
        if ($host !== null && $host !== $path) {
            $this->given[$host] = $path;
        }
        return $host;
    }

    private function translateAny(string $path, string $how, string $mode): ?string
    {
        $protocol = self::findProtocol($path);
        $user = $this->wrappers[$protocol ?? 'file'] ?? null;
        if ($user !== null) {
            if ($protocol !== null && in_array($protocol, $this->remote, true)) {
                foreach (['allow_url_fopen' => true, 'allow_url_include' => $this->isIncluding] as $setting => $counts) {
                    if ($how === 'open' && $counts && !$this->isOn($setting)) {
                        $this->warn("{$protocol}:// wrapper is disabled in the server configuration by {$setting}=0");
                        return null;
                    }
                }
            }
            // A plain path is marked, for the program must get it as it wrote it.
            return $protocol === null ? "{$user[1]}://={$path}" : $user[1] . substr($path, strlen($protocol));
        }
        if ($protocol !== null && $protocol !== 'file' && (isset($this->removed[$protocol]) || !in_array($protocol, self::WRAPPERS, true))) {
            $this->warn("Unable to find the wrapper \"{$protocol}\" - did you forget to enable it when you configured PHP?");
            $protocol = null;
            $path = $this->clean($path);
        }
        if ($protocol === 'file') {
            if (preg_match('~^file://(localhost(?=/))?(/.*)?$~isD', $path, $match) !== 1) {
                return $path; // PHP says that it is on another machine, and does not go there
            }
            $path = $match[2] ?? '/';
        }
        if ($protocol === null || $protocol === 'file') {
            if (isset($this->removed['file'])) {
                $protocol === null || $this->warn('Unable to find the wrapper "file" - did you forget to enable it when you configured PHP?');
                $this->warn('file:// wrapper is disabled in the server configuration');
                return null;
            }
            return $this->translateFile($path, $how);
        }
        switch ($protocol) {
            case 'data':
                return $path;
            case 'php':
                return $this->translatePhp($path, $how, $mode);
            case 'compress.zlib':
                $file = $this->translate(substr($path, 16), $how, $mode);
                return $file === null ? null : "compress.zlib://{$file}";
            case 'glob':
                [$host] = $this->toPattern(substr($path, 7), 0);
                $found = str_contains($host, "\0") ? [] : (glob($host) ?: []);
                $allowed = array_filter($found, fn (string $one) => $this->isAllowed($this->show($one)));
                if ($found !== $allowed) {
                    return $allowed === [] ? "glob://{$this->findBase()}/none*" : throw $this->interpreter->unsupported('A pattern that finds what open_basedir hides is not modelled');
                }
                foreach ($found as $one) {
                    if (!$this->isInside($one)) {
                        throw $this->interpreter->unsupported('A pattern that leads out of the files of the program is not modelled');
                    }
                }
                return "glob://{$host}";
            case 'http':
            case 'https':
                if ($how !== 'open' && $how !== 'list') {
                    return "{$this->findBase()}/none"; // nobody asks the network about these
                }
        }
        if (!$this->isOn('allow_url_fopen') && str_contains('https ftps', $protocol)) {
            $this->warn("{$protocol}:// wrapper is disabled in the server configuration by allow_url_fopen=0");
            return null;
        }
        throw $this->interpreter->unsupported("{$protocol}:// is not modelled: " . (str_contains('https ftps', $protocol) ? 'nothing here reaches the network' : 'only plain files are'));
    }

    /** Whether the setting open_basedir lets the program reach a path. */
    public function isAllowed(string $path): bool
    {
        $allowed = $this->interpreter->settings()->getAllowed();
        if ($allowed === '') {
            return true;
        }
        $wanted = rtrim($this->locate($this->clean($path)), '/');
        foreach (explode(':', $allowed) as $one) {
            $directory = $one === '' ? null : rtrim($this->locate($this->clean($one)), '/');
            if ($directory !== null && ($wanted === $directory || str_starts_with($wanted, "{$directory}/"))) {
                return true;
            }
        }
        return false;
    }

    /** The same, with what PHP says when it does not. */
    public function mayReach(string $path): bool
    {
        if ($this->function === 'link' && $path !== '') {
            $path = $this->clean($path);
        }
        if ($this->isAllowed($path)) {
            return true;
        }
        $path = $this->function === 'linkinfo' ? dirname($path) : $path;
        $this->warn("open_basedir restriction in effect. File({$path}) is not within the allowed path(s): ({$this->interpreter->settings()->getAllowed()})");
        return false;
    }

    private function translateFile(string $path, string $how): ?string
    {
        if (!$this->mayReach($path)) {
            $this->isDenied = true;
            return null;
        }
        $isDevice = in_array($path, self::DEVICES, true) && !in_array($this->function, self::CHANGES, true);
        return $isDevice ? $path : $this->locate($how === 'open' ? $this->clean($path) . ($path[-1] === '/' ? '/' : '') : $path, $how !== 'take');
    }

    private function translatePhp(string $path, string $how, string $mode): ?string
    {
        $what = substr($path, 6);
        $name = strtolower($what);
        if (str_starts_with($name, 'filter/')) {
            $at = strpos($what, '/resource=');
            if ($at === false) {
                return $path;
            }
            $resource = $this->translate(substr($what, $at + 10), $how, $mode);
            $parts = array_map(function (string $part): string {
                [$start, $list] = preg_match('/^((?:read|write)=)?(.*)$/is', $part, $match) === 1 ? [$match[1], $match[2]] : ['', $part];
                return $start . implode('|', array_map(fn (string $one) => rawurlencode($this->findFilter(urldecode($one)) ?? urldecode($one)), explode('|', $list)));
            }, explode('/', substr($what, 7, max(0, $at - 7))));
            return $resource === null ? null : 'php://filter/' . implode('/', $parts) . "/resource={$resource}";
        }
        // The host says what is wrong with these, and opens nothing.
        if (preg_match('~^(fd/?|fd/-[1-9]\d*|fd/\d{8,}|fd/\d+/.*|(fd|stdin|stdout|stderr|input|output|filter)[a-z]+)$~D', $name) === 1) {
            return $path;
        }
        if (preg_match('~^fd/(\d{3,6})$~', $name, $match) === 1 && $match[1] >= 256) {
            $this->tell(($this->calledAs ?? $this->function) . "({$path}): Failed to open stream: Error duping file descriptor {$match[1]}; possibly it doesn't exist: [9]: Bad file descriptor");
            $this->isTold = true;
            return null;
        }
        if (preg_match('~^fd/(\d+)$~', $name, $match) === 1) {
            $name = ['stdin', 'stdout', 'stderr'][(int) $match[1]] ?? throw $this->interpreter->unsupported('Only the first three open files of the process are modelled');
        }
        if (in_array($name, ['output', 'stdout', 'stderr'], true)) {
            return "{$this->register('out', ShownStream::class)}://{$name}";
        }
        if ($name === 'stdin' || $name === 'input') {
            $this->interpreter->request->isRead = $this->interpreter->request->isRead || $name === 'input';
            return "{$this->findBase()}/{$name}";
        }
        return preg_match('~^(fd|filter|stdin|stdout|stderr|input|output)~', $name) === 1 ? throw $this->interpreter->unsupported("{$path} is not modelled") : $path;
    }

    /** The directory of this run. Without one a path would begin at the root of the machine. */
    private function findBase(): string
    {
        return $this->base ?? throw new \LogicException('The directory of this run was not made');
    }

    /** Leaves nothing of the body of the request for php://input. */
    public function clearInput(): void
    {
        $this->interpreter->natives->input = '';
        if ($this->base !== null) { // else nothing was made for this run yet
            file_put_contents("{$this->findBase()}/input", '');
        }
    }

    /** Makes a protocol of the host for one of the program. */
    private function register(string $protocol, string $class, int $flags = 0): string
    {
        foreach (self::$protocols as [$disk, $name]) {
            if ($disk === $this && $class === ShownStream::class && str_ends_with($name, '.out')) {
                return $name;
            }
        }
        $name = 'tlaphp.' . ++self::$count . ".{$protocol}";
        stream_wrapper_register($name, $class, $flags);
        self::$protocols[self::$count] = [$this, $name];
        return $name;
    }

    /** @return array{self, string} whose stream a path of the host is, and what the program calls it */
    public static function read(string $path): array
    {
        [, $number, $rest] = explode('.', $path, 3);
        return [self::$protocols[(int) $number][0], $rest];
    }

    /** Where a pattern looks on the host, with the start of that and how the program writes it. @return array{string, string, string} */
    private function toPattern(string $pattern, int $flags): array
    {
        $hasBraces = ($flags & GLOB_BRACE) !== 0;
        $fixed = substr($pattern, 0, strcspn($pattern, $hasBraces ? '*?[\\{' : '*?[\\'));
        $at = strrpos($fixed, '/');
        [$start, $rest] = $at === false ? ['', $pattern] : [substr($pattern, 0, $at + 1), substr($pattern, $at + 1)];
        // One name after a dot may be `..`, and what is after that would be above.
        if (preg_match('~(^|[/,{}\\\\])\.[^/]*/|\{/|,/~', $rest) === 1) {
            throw $this->interpreter->unsupported('A pattern that may climb out of its directory is not modelled');
        }
        $host = rtrim($this->locate($start === '' ? '.' : $start), '/');
        $this->list($host, substr_count($rest, '/'));
        $escaped = ($flags & GLOB_NOESCAPE) !== 0 ? $host : addcslashes($host, '*?[\\' . ($hasBraces ? '{},' : ''));
        return ["{$escaped}/{$rest}", "{$host}/", $start];
    }

    /** The file that a name leads to by the include_path, or null. */
    private function search(string $path, ?string $directory = null): ?string
    {
        if (self::findProtocol($path) !== null || preg_match('~^(/|\.\.?/)~', $path) === 1) {
            return null;
        }
        foreach ([...preg_split('~:(?!//)~', $this->interpreter->includePath) ?: [], $directory ?? dirname($this->interpreter->where()[0])] as $one) {
            if (isset($this->wrappers[self::findProtocol($one) ?? '']) && @stat((string) $this->translateAny("{$one}/{$path}", 'follow', 'r')) !== false) {
                return "{$one}/{$path}";
            }
            if ($one !== '' && self::findProtocol($one) === null && file_exists($this->locate($this->clean("{$one}/{$path}")))) {
                return $this->clean("{$one}/{$path}");
            }
        }
        return null;
    }

    /**
     * What to include for a path: the name that the file then has, and its text when that is not what the host has there.
     * Null when it cannot be opened, which was told.
     *
     * @return array{string, ?string}|null
     */
    public function findIncluded(string $path, string $directory, string $how): ?array
    {
        if (str_contains($path, "\0") || $path === '') {
            throw $this->interpreter->error('ValueError', 'Path must not be empty');
        }
        $protocol = self::findProtocol($path);
        $isFile = ($protocol === null || $protocol === 'file') && !isset($this->wrappers['file']) && !isset($this->removed['file']);
        $saved = [$this->given, $this->function, $this->calledAs];
        [$this->given, $this->function, $this->calledAs] = [[], 'fopen', $how];
        $this->isPastFile = false;
        try {
            if ($isFile && $protocol === null) {
                $found = $this->search($path, $directory);
            }
            $name = $isFile ? $found ?? $this->clean((string) preg_replace('~^file://~i', '', $path)) : $path;
            if (!$isFile && $protocol !== null && !in_array($protocol, ['glob', 'phar'], true) && !$this->isOn('allow_url_include')) {
                $isRemote = $protocol === 'data' || in_array($protocol, ['http', 'https', 'ftp', 'ftps'], true) || $this->isRemote($protocol);
                if ($isRemote || preg_match('~^php://(input|stdin|fd|stdout|stderr|output)~i', $path) === 1) {
                    $this->warn($isRemote ? "{$protocol}:// wrapper is disabled in the server configuration by allow_url_include=0" : 'URL file-access is disabled in the server configuration');
                    $this->interpreter->warn("{$how}({$path}): Failed to open stream: " . ($isRemote ? 'no suitable wrapper could be found' : 'operation failed'));
                    return null;
                }
            }
            $isFile = $isFile && self::findProtocol($name) === null;
            $this->isIncluding = !$isFile;
            $host = $this->translate($name, 'open');
            if ($host === null) {
                $this->interpreter->warn("{$how}({$path}): Failed to open stream: " . $this->findReason());
                return null;
            }
            $this->given = [$host => $path];
            $stream = fopen($host, 'rb');
            if ($this->thrown !== null) {
                [$thrown, $this->thrown] = [$this->thrown, null];
                throw $thrown;
            }
            if ($stream === false) {
                return null;
            }
            $this->facts[get_resource_id($stream)] = [];
            if (!$isFile) {
                stream_set_read_buffer($stream, 0);
            }
            $text = $isFile && is_dir($host) ? false : stream_get_contents($stream);
            fclose($stream);
            if ($text === false) {
                $this->interpreter->warn("{$how}({$path}): Failed to open stream: Is a directory");
                return null;
            }
            $this->given = [];
            $name = $isFile ? $this->show($host) : $name;
            return [$name, $isFile && is_file($name) && array_filter($this->sources, static fn (string $source) => str_starts_with($name, "{$source}/")) !== [] && file_get_contents($name) === $text ? null : $text];
        } finally {
            [$this->given, $this->function, $this->calledAs] = $saved;
            $this->isIncluding = false;
        }
    }

    /** Why a path led to nothing that the host could be asked for. */
    private function findReason(): string
    {
        [$isDenied, $this->isDenied] = [$this->isDenied, false];
        if ($this->isTold) {
            $this->isTold = false;
            return '';
        }
        return $isDenied ? 'Operation not permitted' : 'no suitable wrapper could be found';
    }

    private function isOn(string $setting): bool
    {
        return $this->interpreter->settings()->isOn($setting);
    }

    private function isRemote(string $protocol): bool
    {
        return isset($this->wrappers[$protocol]) && in_array($protocol, $this->remote, true);
    }

    /** @var list<string> protocols of the program that it registered as remote ones */
    private array $remote = [];

    // Calls

    private function warn(string $message, int $level = E_WARNING): void
    {
        $this->tell(($this->calledAs ?? $this->function) . "(): {$message}", $level);
    }

    private function tell(string $message, int $level = E_WARNING): void
    {
        if ($this->throws !== null && ($level & (E_NOTICE | E_USER_NOTICE | E_DEPRECATED | E_USER_DEPRECATED)) === 0) {
            throw $this->interpreter->error($this->throws, $message);
        }
        $this->interpreter->warn($message, $level);
    }

    /** What the classes of PHP for files and directories ask for. */
    public function serve(string $what, mixed ...$args): mixed
    {
        switch ($what) {
            case 'check':
                [$as, $parameter, $path] = $args;
                return str_contains($path, "\0") ? throw $this->interpreter->error('ValueError', "{$as}(): Argument #1 (\${$parameter}) must not contain any null bytes") : null;
            case 'call':
                [$as, $name] = $args;
                return $this->call($name, array_slice($args, 2), true, $as);
            case 'throw':
            case 'open':
                [$as, $name, $path, $class] = $args;
                return $this->call($name, [$path, ...array_slice($args, 4)], true, $as, $class);
            case 'ask':
                [$name, $path] = $args;
                $said = null;
                set_error_handler(static function (int $level, string $message) use (&$said): bool {
                    $said = preg_replace('/^\w+\(.*?\): /', '', $message);
                    return true;
                });
                try {
                    $result = $this->call($name, [$path], true);
                } finally {
                    restore_error_handler();
                }
                return $said === null ? $result : [$said];
            case 'hold':
                $this->held[get_resource_id($args[0])] = true;
                return null;
            case 'truncates':
                return $this->canTruncate($args[0]);
        }
        throw new \LogicException($what);
    }

    private function canTruncate(mixed $stream): bool
    {
        $this->isAsking = true;
        $found = stream_get_meta_data($stream);
        $this->isAsking = false;
        $wrapper = $found['wrapper_data'] ?? null;
        return $wrapper instanceof UserStream ? $wrapper->canTruncate() : !$wrapper instanceof ShownStream && !in_array($found['stream_type'], ['Input', 'Output', 'RFC2397'], true);
    }

    /**
     * Takes a stream that was made for the program.
     *
     * @param resource $stream
     * @param array<string, mixed> $facts
     */
    public function know($stream, array $facts): void
    {
        $this->facts[get_resource_id($stream)] = $facts;
    }

    /** Makes the file that a socket has. Says no when there is something. */
    public function place(string $path): bool
    {
        $host = $this->locate($path, false);
        return !file_exists($host) && !is_link($host) && is_dir(dirname($host)) && touch($host);
    }

    public function isThere(string $path): bool
    {
        return str_starts_with($path, "\0") || file_exists($this->locate($path));
    }

    /** What a method of the program's stream would say in the name of the function that uses the stream. */
    /** Whether the function that runs only wants to know what a stream is, and says nothing when it cannot. */
    public function isAskingForTerminal(): bool
    {
        return $this->function === 'stream_isatty' || $this->function === 'posix_isatty';
    }

    public function complain(string $message): void
    {
        $this->warn($message);
    }

    public function getInterpreter(): Interpreter
    {
        return $this->interpreter;
    }

    /** @param list<mixed> $args */
    public function call(string $name, array $args, bool $isStrict, ?string $as = null, ?string $throws = null): mixed
    {
        $saved = [$this->given, $this->function, $this->calledAs, $this->throws];
        $as ??= $this->interpreter->current?->isStub === true ? $this->findMethod() : null;
        [$this->given, $this->function, $this->calledAs, $this->throws] = [[], $name, $as, $throws];
        $this->isPastFile = false;
        if ($throws !== null) {
            set_error_handler(function (int $level, string $message): bool {
                $this->tell($this->show($message), $level);
                return true;
            });
        }
        try {
            if (($args[0] ?? null) instanceof Obj && ($first = (Natives::reflect($name))->getParameters()[0])->getType() === null) {
                throw $this->interpreter->error('TypeError', "{$name}(): Argument #1 (\${$first->getName()}) must be of type resource, {$args[0]->class} given");
            }
            $result = $this->run($name, $args, $isStrict);
            if ($this->thrown !== null) {
                [$thrown, $this->thrown] = [$this->thrown, null];
                throw $thrown;
            }
            if (is_resource($result) && get_resource_type($result) === 'stream') {
                $this->facts[get_resource_id($result)] ??= [];
            }
            return $result;
        } finally {
            $throws === null || restore_error_handler();
            [$this->given, $this->function, $this->calledAs, $this->throws] = $saved;
        }
    }

    /** The method of PHP that the program called, when one is running. */
    private function findMethod(): ?string
    {
        for ($scope = $this->interpreter->current; $scope?->caller?->isStub === true;) {
            $scope = $scope->caller;
        }
        return $scope?->class === null || str_ends_with($scope->function->name, '_') ? null : "{$scope->class->name}::{$scope->function->name}";
    }

    /** @param list<mixed> $args */
    private function run(string $name, array $args, bool $isStrict): mixed
    {
        if (Network::has($name)) {
            return $this->network->call($name, $args);
        }
        if (str_starts_with($name, 'realpath_cache_')) {
            throw $this->interpreter->unsupported('What PHP remembers of paths is not modelled');
        }
        if (Processes::has($name)) {
            return (new Processes($this->interpreter, $this))->call($name, $args);
        }
        if (in_array($name, ['fread', 'fgets', 'fgetc', 'stream_get_line'], true) && $this->network->isLonely($args[0] ?? null)) {
            return false;
        }
        if (isset(self::OPENS[$name])) {
            return $this->open($name, $args, $isStrict);
        }
        $how = isset(self::FOLLOWS[$name]) ? 'follow' : 'take';
        foreach (self::FOLLOWS[$name] ?? self::TAKES[$name] ?? [] as $index) {
            if (!is_string($args[$index] ?? null)) {
                continue;
            }
            if ($name === 'mkdir' && ($args[2] ?? false) && self::findProtocol($args[$index]) === null) {
                $args[$index] = $this->clean($args[$index]);
            }
            $host = $this->translate($args[$index], $how);
            if ($host === null) {
                return false;
            }
            $args[$index] = $host;
        }
        return match ($name) {
            'unlink', 'rmdir', 'rename' => $this->move($name, $args, $isStrict),
            'link' => $this->linkAgain($args, $isStrict),
            'readlink' => $this->readLink($args[0]),
            'symlink' => $this->makeLink(...$args),
            'opendir', 'dir', 'scandir' => $this->openDirectory($name, $args, $isStrict),
            'realpath' => $this->findReal($args[0]),
            'tempnam' => $this->makeTemporary($args[0], $args[1]),
            'tmpfile' => $this->openTemporary(),
            'glob' => $this->glob($args[0], $args[1] ?? 0),
            'chdir' => $this->enter($args[0]),
            'getcwd' => $this->base === null || is_dir($this->locate($this->getDirectory())) ? $this->getDirectory() : false,
            'sys_get_temp_dir' => rtrim((string) $this->interpreter->settings()->get('sys_temp_dir'), '/') ?: '/tmp',
            'umask' => $this->mask($args),
            'stream_resolve_include_path' => $this->resolve($args[0]),
            'is_uploaded_file' => isset($this->interpreter->request->uploads[$args[0]]),
            'move_uploaded_file' => $this->moveUpload($args[0], $args[1]),
            'getlastmod', 'getmyinode', 'getmyuid', 'getmygid' => $this->askMain($name),
            'get_resources' => $this->listResources($args[0] ?? null),
            default => str_starts_with($name, 'stream_') || in_array($name, ['hash_update_stream', 'fclose', 'gzclose', 'get_resource_type', 'socket_get_status', 'fsync', 'fdatasync', 'ftruncate', 'posix_isatty'], true) ? $this->useStream($name, $args, $isStrict) : $this->host($name, $args, $isStrict),
        };
    }

    /**
     * Calls a function of PHP. Its name is one of those above, and never comes from the program.
     *
     * @param list<mixed> $args
     */
    private function host(string $name, array $args, bool $isStrict): mixed
    {
        if (!self::has($name)) {
            throw new \LogicException($name);
        }
        if ($name === 'getimagesize' && array_key_exists(1, $args)) {
            $args[1] = null; // it is only written to
        }
        foreach ($args as $index => $arg) {
            if (($arg instanceof Obj ? $arg->host : null) instanceof \HashContext) {
                $args[$index] = $arg->host;
            } elseif ((is_array($arg) && !str_starts_with($name, 'stream_')) || $arg instanceof Obj) {
                $args[$index] = $this->interpreter->natives->plain($arg, $name);
            }
        }
        if (!in_array($name, ['readfile', 'readgzfile', 'fpassthru', 'gzpassthru', 'highlight_file', 'show_source', 'iptcembed'], true)) {
            return $this->interpreter->limitMemory($args, static fn () => $isStrict ? $name(...$args) : Weak::call($name, $args));
        }
        // What the host prints is for the program.
        ob_start();
        try {
            return $this->interpreter->limitMemory($args, static fn () => $isStrict ? $name(...$args) : Weak::call($name, $args));
        } finally {
            $this->interpreter->output .= ob_get_clean();
        }
    }

    /** @param list<mixed> $args */
    private function open(string $name, array $args, bool $isStrict): mixed
    {
        if (($name === 'highlight_file' || $name === 'show_source') && is_string($args[0]) && self::findProtocol($args[0]) === 'data' && $this->isOn('allow_url_include')) {
            $text = $this->interpreter->natives->call('file_get_contents', [$args[0]], $isStrict);
            return $text === false ? false : $this->interpreter->natives->call('highlight_string', [$text, $args[1] ?? false], $isStrict);
        }
        $mode = match ($name) {
            'fopen', 'gzopen' => (string) ($args[1] ?? 'r'),
            'file_put_contents' => 'w',
            default => 'r',
        };
        [$at, $bit] = self::SEARCHES[$name] ?? [null, 0];
        $isSearched = $at === null ? in_array($name, ['highlight_file', 'show_source', 'php_strip_whitespace', 'parse_ini_file'], true) : ((int) ($args[$at] ?? 0) & $bit) !== 0;
        $path = null;
        foreach (self::OPENS[$name] as $index) {
            if (!is_string($args[$index] ?? null)) {
                continue;
            }
            $path = $args[$index];
            $found = $isSearched ? $this->search($path) : null;
            $host = $this->translate($found ?? $path, 'open', $name === 'copy' && $index === 1 ? 'w' : $mode);
            if ($host === null) {
                $reason = $this->findReason();
                // copy() looks at what it copies before it opens that.
                $reason === '' || $name === 'copy' && $index === 0 && $reason[0] === 'O' || $this->tell(($this->calledAs ?? $name) . "({$path}): Failed to open stream: {$reason}");
                return false;
            }
            if ($host !== '' && $host !== $path) {
                $this->given[$host] = $path;
            }
            $args[$index] = $host;
        }
        if ($isSearched && $at !== null) {
            $args[$at] = is_bool($args[$at]) ? false : $args[$at] & ~$bit;
        }
        if ($name === 'file_put_contents' && isset($args[1])) {
            if ($args[1] instanceof Obj && $this->interpreter->classOf($args[1])->getMethod('__toString') === null) {
                $this->host($name, [$args[0], '', ...array_slice($args, 2)], $isStrict);
                return false;
            }
            $args[1] = $args[1] instanceof Obj ? $this->interpreter->toString($args[1]) : $args[1];
        }
        if ($name === 'parse_ini_file' && ($args[2] ?? INI_SCANNER_NORMAL) !== INI_SCANNER_RAW && is_string($args[0]) && @is_file($args[0]) && is_readable($args[0])) {
            $text = (string) file_get_contents($args[0]);
            $filled = $this->interpreter->natives->fillConstants($text);
            if ($filled !== $text) {
                // In another file, for the program can look at this one.
                file_put_contents("{$this->findBase()}/ini", $filled);
                $this->given["{$this->findBase()}/ini"] = (string) $path;
                $args[0] = "{$this->findBase()}/ini";
            }
        }
        $result = $this->host($name, $args, $isStrict);
        if (($name === 'fopen' || $name === 'gzopen') && is_resource($result)) {
            $this->facts[get_resource_id($result)] = $name === 'gzopen' ? [] : $this->describe((string) $path, $mode);
        }
        return $result;
    }

    /** @return array<string, mixed> */
    private function describe(string $path, string $mode): array
    {
        $facts = str_starts_with(strtolower($path), 'php://filter') ? [] : ['uri' => $path];
        return match (isset($this->wrappers['php']) ? '' : strtolower($path)) {
            'php://output' => ['wrapper_type' => 'PHP', 'stream_type' => 'Output', 'mode' => 'wb', 'seekable' => false] + $facts,
            'php://stdin', 'php://fd/0', 'php://stdout', 'php://fd/1', 'php://stderr', 'php://fd/2' => ['wrapper_type' => 'PHP', 'stream_type' => 'STDIO', 'mode' => $mode] + $facts,
            'php://input' => ['wrapper_type' => 'PHP', 'stream_type' => 'Input', 'mode' => 'rb'] + $facts,
            default => $facts,
        };
    }

    /** The stream that STDIN, STDOUT or STDERR is. */
    public function openStandard(string $name): mixed
    {
        return $this->call('fopen', ['php://' . strtolower($name), $name === 'STDIN' ? 'rb' : 'wb'], true);
    }

    /** Adds a line to the log of errors, if the file can be written. */
    public function log(string $path, string $text): bool
    {
        $host = $this->locate($this->clean($path));
        return is_dir(dirname($host)) && @file_put_contents($host, '[' . date('d-M-Y H:i:s') . ' ' . date_default_timezone_get() . "] {$text}\n", FILE_APPEND) !== false;
    }

    /** What error_log() does with a file. */
    public function append(string $path, string $text): bool
    {
        $stream = $this->call('fopen', [$path, 'a'], true, 'error_log');
        return is_resource($stream) && fwrite($stream, $text) !== false && fclose($stream);
    }

    /** Shows what is written to one of the streams that lead out of the process. */
    public function write(string $name, string $text): void
    {
        $interpreter = $this->interpreter;
        if ($name === 'output' || $interpreter->buffers === []) {
            $interpreter->output .= $text;
        } else {
            $interpreter->buffers[0][0] .= $text; // it goes past all that ob_start() keeps
        }
    }

    // Files and directories

    /** @param list<string> $args */
    private function move(string $name, array $args, bool $isStrict): mixed
    {
        if ($name !== 'unlink' && str_starts_with($args[0], '/')) {
            $this->list($args[0], $name === 'rename' && is_dir($args[0]) && !is_link($args[0]) ? 20 : 0);
        }
        $path = $this->show_($args[0]);
        if ($name === 'rename' && $path !== null && $path === $this->show_($args[1])) {
            return $this->host($name, $args, $isStrict); // the same file
        }
        if ($name === 'rename' && $path !== null && ($new = $this->show_($args[1])) !== null) {
            $this->checkLinks($args[0], $new);
        }
        $result = $this->host($name, $args, $isStrict);
        if ($result === true && $path !== null) {
            $this->gone[$path] = true;
            unset($this->listed[$path]);
            if ($name === 'rename' && ($new = $this->show_($args[1])) !== null) {
                $this->listed[$new] = true;
            }
        }
        return $result;
    }

    private function moveUpload(string $from, string $to): bool
    {
        if (!isset($this->interpreter->request->uploads[$from])) {
            return false;
        }
        unset($this->interpreter->request->uploads[$from]);
        return $this->call('rename', [$from, $to], false) === true;
    }

    /** The path of a file on the host as the program has it from the root, or null for what is no such file. */
    private function show_(string $host): ?string
    {
        return $this->base !== null && str_starts_with($host, "{$this->root}/") ? rtrim(substr($host, strlen($this->root)), '/') : null;
    }

    /**
     * The host follows links by itself where a pattern has a name after its first wildcard, so none may lead above the
     * root from where it gets, not even one in a directory that is moved.
     */
    private function checkLinks(string $host, string $path): void
    {
        if (is_link($host)) {
            $written = $this->targets[lstat($host)['ino'] ?? 0] ?? null;
            $target = $written ?? (string) readlink($host);
            if (!str_starts_with($target, '/') && ($written !== null || $this->climbs($target, dirname($path)))) {
                throw $this->interpreter->unsupported('A link that would lead above the root in its new place is not modelled');
            }
        } elseif (is_dir($host)) {
            foreach (@scandir($host) ?: [] as $name) {
                $name === '.' || $name === '..' || $this->checkLinks("{$host}/{$name}", "{$path}/{$name}");
            }
        }
    }

    /** Whether a relative target may lead above the root. After a name, which can be a link, `..` can lead anywhere. */
    private function climbs(string $target, ?string $from): bool
    {
        if (preg_match('~(^|/)(?!\.{0,2}(/|$))[^/]+/(.*/)?\.\.(/|$)~s', $target) === 1) {
            return true;
        }
        $depth = count(array_filter(explode('/', (string) $from), static fn (string $part) => $part !== ''));
        foreach (explode('/', $target) as $part) {
            $depth += $part === '..' ? -1 : ($part === '' || $part === '.' ? 0 : 1);
            if ($depth < 0) {
                return true;
            }
        }
        return false;
    }

    /** @param list<mixed> $args */
    private function linkAgain(array $args, bool $isStrict): mixed
    {
        // Asking whether it is a link in another way would leave it in the cache of stat().
        if (!str_contains($args[0], "\0") && @readlink($args[0]) !== false && $this->show_($args[0]) !== null && ($new = $this->show_($args[1])) !== null) {
            $this->checkLinks($args[0], $new);
        }
        return $this->host('link', $args, $isStrict);
    }

    private function makeLink(string $target, string $link): bool
    {
        if (str_contains($target, "\0") || str_contains($link, "\0")) {
            return symlink($target, $link);
        }
        if (self::findProtocol($target) !== null || self::findProtocol($link) !== null) {
            $this->warn('Unable to symlink to a URL');
            return false;
        }
        if ($target !== '' && $link !== '' && $this->interpreter->settings()->getAllowed() !== '') {
            $place = $this->clean($link);
            if (!$this->mayReach($this->clean(str_starts_with($target, '/') ? $target : dirname($place) . "/{$target}")) || !$this->mayReach($place)) {
                return false;
            }
        }
        $host = $this->translate($link, 'take');
        if ($host === null || $target === '' || $link === '') {
            return symlink($target, (string) $host);
        }
        $from = dirname((string) $this->show_($host));
        $isAbsolute = str_starts_with($target, '/');
        $isKept = $isAbsolute ? !str_contains($target, '..') : !$this->climbs($target, $from);
        $written = $isAbsolute || !$isKept ? $this->root . ($isKept ? $target : $this->clean($isAbsolute ? $target : "{$from}/{$target}")) : $target;
        $result = symlink($written, $host);
        if ($result) {
            $inode = lstat($host)['ino'] ?? 0;
            unset($this->targets[$inode]);
            if (!$isKept) {
                $this->targets[$inode] = $target;
            }
        }
        return $result;
    }

    private function readLink(string $host): string|false
    {
        $target = readlink($host);
        if ($target === false) {
            return false;
        }
        return $this->targets[lstat($host)['ino'] ?? 0] ?? (str_starts_with("{$target}/", "{$this->root}/") ? (substr($target, strlen($this->root)) ?: '/') : $target);
    }

    /** @param list<mixed> $args */
    private function openDirectory(string $name, array $args, bool $isStrict): mixed
    {
        $path = $args[0];
        $host = $this->translate($path, 'list');
        if ($host === null) {
            if ($this->isDenied) {
                $this->tell(($this->calledAs ?? $name) . "({$path}): Failed to open directory: " . $this->findReason());
                $name === 'scandir' && $this->tell('scandir(): (errno 1): Operation not permitted');
            }
            return false;
        }
        $this->list($host);
        $args[0] = $host;
        $result = $this->host($name, $args, $isStrict);
        if ($name === 'dir' && $result instanceof \Directory) {
            $this->facts[get_resource_id($result->handle)] = [];
            $this->directories[get_resource_id($result->handle)] = true;
            return $this->interpreter->make($this->interpreter->need('Directory'), ['path' => $path, 'handle' => $result->handle]);
        }
        if (is_resource($result)) {
            $this->directories[get_resource_id($result)] = true;
        }
        return $result;
    }

    private function findReal(string $path): string|false
    {
        if (str_contains($path, "\0")) {
            return realpath($path);
        }
        $host = $this->locate($path === '' ? '.' : $path);
        if (!str_starts_with($path, '/') && $path !== '' && $this->clean($path) === $this->getDirectory() && !is_dir($host)) {
            return '.'; // where the program is was removed
        }
        $real = realpath($host);
        $found = $real === false ? false : (substr($real, strlen($this->root)) ?: '/');
        return $found !== false && $this->mayReach($found) ? $found : false;
    }

    private function resolve(string $path): string|false
    {
        if ($path === '' || str_contains($path, "\0")) {
            return stream_resolve_include_path($path);
        }
        $found = $this->search($path);
        return $this->findReal($found ?? $path);
    }

    private function enter(string $path): bool
    {
        if ($path === '' || str_contains($path, "\0")) {
            return chdir($path);
        }
        $host = $this->translate($path, 'follow');
        $before = (string) getcwd();
        if ($host === null || !chdir($host)) {
            return false;
        }
        chdir($before);
        $this->interpreter->directory = $this->findReal($path) ?: $path;
        return true;
    }

    /** @param list<mixed> $args */
    private function mask(array $args): int
    {
        if (($args[0] ?? null) === null) {
            return umask();
        }
        $before = umask($args[0]);
        $this->mask ??= $before;
        return $before;
    }

    private function makeTemporary(string $directory, string $prefix): string|false
    {
        if (str_contains($directory . $prefix, "\0")) {
            return tempnam($directory, $prefix);
        }
        if ($directory !== '' && !$this->mayReach($directory)) {
            return false;
        }
        $host = $directory === '' ? '' : rtrim($this->locate($this->clean($directory)), '/');
        if ($host === '' || !is_dir($host) || !is_writable($host) || !is_executable($host)) {
            if ($host !== '') {
                $this->warn("file created in the system's temporary directory", E_NOTICE);
            }
            $this->start();
            $host = "{$this->root}/tmp";
        }
        if (!$this->mayReach($this->show($host))) {
            return false;
        }
        $made = tempnam($host, $prefix);
        return $made === false ? false : $this->show($made);
    }

    private function openTemporary(): mixed
    {
        $this->start();
        $host = (string) tempnam("{$this->root}/tmp", 'php');
        $stream = fopen($host, 'r+b');
        if ($stream !== false) {
            $this->temporary[get_resource_id($stream)] = $host;
            $this->facts[get_resource_id($stream)] = ['uri' => $this->show($host)];
        }
        return $stream;
    }

    /** Whether the host found this below the root, whatever links it followed there. */
    private function isInside(string $host): bool
    {
        return str_starts_with(realpath(dirname($host)) . '/', "{$this->root}/");
    }

    /** @return list<string>|false */
    private function glob(string $pattern, int $flags): array|false
    {
        if (str_contains($pattern, "\0")) {
            return glob($pattern, $flags);
        }
        [$host, $start, $given] = $this->toPattern($pattern, $flags);
        $found = glob($host, $flags);
        if ($found === false) {
            return false;
        }
        $names = [];
        $isHidden = false;
        foreach ($found as $one) {
            if ($one === $host && !file_exists($one)) {
                $names = $this->isAllowed($pattern) ? [$pattern] : []; // GLOB_NOCHECK
            } elseif (!$this->isAllowed($given . substr($one, strlen($start)))) {
                $isHidden = true;
            } elseif ($this->isInside($one)) {
                $names[] = $given . substr($one, strlen($start));
            }
        }
        return $names === [] && $isHidden ? false : $names;
    }

    /** What PHP knows of the file that it was started with. */
    private function askMain(string $name): int|false
    {
        $host = $this->locate($this->interpreter->program->getMainFile());
        return match ($name) {
            'getlastmod' => filemtime($host),
            'getmyinode' => fileinode($host),
            'getmyuid' => fileowner($host),
            default => filegroup($host),
        };
    }

    /** @return array<int, resource> what is open in the program */
    private function listResources(?string $type): array
    {
        if ($type !== null && !in_array($type, ['stream', 'persistent stream', 'Unknown'], true)) {
            throw $this->interpreter->unsupported("get_resources() for {$type} is not modelled");
        }
        $contexts = get_resources('stream-context');
        if ($type === null && count($contexts) > 1) {
            throw $this->interpreter->unsupported('get_resources() where there are contexts of streams is not modelled');
        }
        // The first stream that is opened makes a context for all.
        $contexts = $type === null && count($this->facts) > 3 ? $contexts : [];
        $streams = array_filter(get_resources('stream'), fn (mixed $stream, int $id) => isset($this->facts[$id]) && ($type === null || Network::nameType($stream) === $type), ARRAY_FILTER_USE_BOTH) + $contexts;
        ksort($streams);
        return $streams;
    }

    // Streams

    /** @param list<mixed> $args */
    private function useStream(string $name, array $args, bool $isStrict): mixed
    {
        switch ($name) {
            case 'get_resource_type':
                return is_resource($args[0] ?? null) ? Network::nameType($args[0]) : $this->host($name, $args, $isStrict);
            case 'fclose':
                $id = is_resource($args[0] ?? null) ? get_resource_id($args[0]) : null;
                if ($id !== null && isset($this->held[$id]) && $this->calledAs === null) {
                    $this->warn(PHP_VERSION_ID >= 80500 ? 'cannot close the provided stream, as it must not be manually closed' : "{$id} is not a valid stream resource");
                    return false;
                }
                $result = $this->host($name, $args, $isStrict);
                if ($id !== null && isset($this->temporary[$id])) {
                    @unlink($this->temporary[$id]);
                    unset($this->temporary[$id]);
                }
                return $result;
            case 'fsync':
            case 'fdatasync':
                if (in_array(strtolower($this->facts[is_resource($args[0] ?? null) ? get_resource_id($args[0]) : -1]['uri'] ?? ''), ['php://stdin', 'php://fd/0'], true)) {
                    return false; // what a program reads there is no file
                }
                break;
            case 'ftruncate':
                if (is_resource($args[0] ?? null) && get_resource_type($args[0]) === 'stream' && ($args[1] ?? -1) >= 0 && !$this->canTruncate($args[0])) {
                    $this->warn("Can't truncate this stream!");
                    return false;
                }
                break;
            case 'stream_get_meta_data':
            case 'socket_get_status':
                return $this->describeStream($this->host($name, $args, $isStrict), get_resource_id($args[0]));
            case 'posix_isatty':
            case 'stream_isatty':
                $facts = $this->facts[is_resource($args[0]) ? get_resource_id($args[0]) : -1] ?? [];
                $number = ['php://stdin' => 0, 'php://fd/0' => 0, 'php://stdout' => 1, 'php://fd/1' => 1, 'php://stderr' => 2, 'php://fd/2' => 2][strtolower($facts['uri'] ?? '')] ?? null;
                return ($facts['stream_type'] ?? '') === 'STDIO' ? in_array($number, $this->interpreter->request->terminals, true) : $this->host($name, $args, $isStrict);
            case 'stream_is_local':
                if (is_string($args[0])) {
                    $protocol = self::findProtocol($args[0]);
                    return !in_array($protocol, ['http', 'https', 'ftp', 'ftps', 'data', ...$this->remote], true);
                }
                break;
            case 'stream_context_set_params':
            case 'stream_context_create':
                $index = 1;
                if (isset($args[$index]['options'])) {
                    $args[$index] = array_map(static fn (mixed $value) => $value, $args[$index]); // no references
                }
                if (isset($args[$index]['notification'])) {
                    $notified = $args[$index]['notification'];
                    if ($this->interpreter->toLambda($notified, $why) === null) {
                        $parameter = $name === 'stream_context_create' ? 'options' : 'context';
                        throw $this->interpreter->error('TypeError', "{$name}(): Argument #1 (\${$parameter}) must be an array with valid callbacks as values, {$why}");
                    }
                    unset($args[$index]['notification']);
                }
                $result = $this->host($name, $args, $isStrict);
                if (isset($notified)) {
                    $this->notified[get_resource_id($name === 'stream_context_create' ? $result : $args[0])] = $notified;
                }
                return $result;
            case 'stream_context_get_params':
                $result = $this->host($name, $args, $isStrict);
                $notified = $this->notified[get_resource_id($args[0])] ?? null;
                return $notified === null ? $result : ['notification' => $notified] + $result;
            case 'stream_filter_append':
            case 'stream_filter_prepend':
                if (isset($args[1])) {
                    $args[1] = $this->findFilter($args[1]) ?? $args[1];
                }
                break;
            case 'stream_filter_register':
                return $this->registerFilter($args[0], $args[1]);
            case 'stream_get_filters':
                return [...array_values(array_filter(stream_get_filters(), static fn (string $filter) => !str_starts_with($filter, 'tlaphp.'))), ...array_map(strval(...), array_keys($this->userFilters))];
            case 'stream_bucket_new':
            case 'stream_bucket_make_writeable':
                return $this->wrapBucket($this->host($name, $args, $isStrict));
            case 'stream_bucket_append':
            case 'stream_bucket_prepend':
                return $this->giveBucket($name, $args);
            case 'stream_get_wrappers':
                return [...array_values(array_filter(self::WRAPPERS, fn (string $one) => !isset($this->removed[$one]) && !isset($this->wrappers[$one]))), ...array_map(strval(...), array_keys($this->wrappers))];
            case 'stream_wrapper_register':
            case 'stream_register_wrapper':
                return $this->registerWrapper($args[0], $args[1], $args[2] ?? 0);
            case 'stream_wrapper_unregister':
                return $this->unregisterWrapper($args[0]);
            case 'stream_wrapper_restore':
                return $this->restoreWrapper($args[0]);
            case 'stream_socket_pair':
                foreach ($result = $this->host($name, $args, $isStrict) ?: [] as $stream) {
                    $this->facts[get_resource_id($stream)] = [];
                }
                return $result === [] ? false : $result;
        }
        return $this->host($name, $args, $isStrict);
    }

    /**
     * @param array<string, mixed> $found
     * @return array<string, mixed>
     */
    private function describeStream(array $found, int $id): array
    {
        $facts = $this->facts[$id] ?? [];
        if (($found['wrapper_data'] ?? null) instanceof UserStream) {
            $found['wrapper_data'] = $found['wrapper_data']->getObject();
        } elseif (($found['wrapper_data'] ?? null) instanceof ShownStream) {
            unset($found['wrapper_data']);
        }
        if (isset($found['uri'])) {
            $found['uri'] = $this->show($found['uri']);
        }
        return array_replace($found, $facts);
    }

    private function registerWrapper(string $protocol, string $class, int $flags): bool
    {
        $found = $this->interpreter->findClass($class) ?? throw $this->interpreter->error('TypeError', "{$this->function}(): Argument #2 (\$class) must be a valid class name, {$class} given");
        $key = strtolower($protocol);
        if (isset($this->wrappers[$key]) || (in_array($key, self::WRAPPERS, true) && !isset($this->removed[$key]))) {
            $this->warn("Protocol {$protocol}:// is already defined.");
            return false;
        }
        if (preg_match('/^[a-z0-9+.-]+$/i', $protocol) !== 1) {
            $this->warn("Invalid protocol scheme specified. Unable to register wrapper class {$found->name} to {$protocol}://");
            return false;
        }
        $this->wrappers[$key] = [$found->name, $this->register($key, $found->getMethod('stream_seek') === null && $found->getMethod('__call') === null ? UserStream::class : SeekingStream::class, $flags)];
        if (($flags & STREAM_IS_URL) !== 0) {
            $this->remote[] = $key;
        }
        return true;
    }

    private function unregisterWrapper(string $protocol): bool
    {
        $key = strtolower($protocol);
        if (isset($this->wrappers[$key])) {
            unset($this->wrappers[$key]);
            $this->remote = array_values(array_diff($this->remote, [$key]));
        } elseif (!in_array($key, self::WRAPPERS, true) || isset($this->removed[$key])) {
            $this->warn("Unable to unregister {$protocol}://");
            return false;
        }
        if (in_array($key, self::WRAPPERS, true)) {
            $this->removed[$key] = true;
        }
        return true;
    }

    private function restoreWrapper(string $protocol): bool
    {
        $key = strtolower($protocol);
        if (!in_array($key, self::WRAPPERS, true)) {
            $this->warn("{$protocol}:// never existed, nothing to restore");
            return false;
        }
        if (!isset($this->wrappers[$key]) && !isset($this->removed[$key])) {
            $this->warn("{$protocol}:// was never changed, nothing to restore", E_NOTICE);
            return true;
        }
        unset($this->wrappers[$key], $this->removed[$key]);
        return true;
    }

    /** The class whose objects are the streams of a protocol. */
    public function findWrapper(string $protocol): string
    {
        return $this->wrappers[$protocol][0] ?? throw new \LogicException($protocol);
    }

    // Filters

    private function registerFilter(string $filter, string $class): bool
    {
        if ($filter === '' || $class === '') {
            throw $this->interpreter->error('ValueError', 'stream_filter_register(): Argument #' . ($filter === '' ? '1 ($filter_name)' : '2 ($class)') . ' must be a non-empty string');
        }
        if (isset($this->userFilters[$filter]) || in_array($filter, stream_get_filters(), true)) {
            return false;
        }
        $number = ++self::$count;
        self::$filters[$number] = [\WeakReference::create($this), $class];
        stream_filter_register("tlaphp.{$number}.*", UserFilter::class);
        $this->userFilters[$filter] = "tlaphp.{$number}.";
        return true;
    }

    /** The name on the host of a filter of the program, found as PHP does, or null for one of PHP. */
    private function findFilter(string $filter): ?string
    {
        if (stripos($filter, 'tlaphp.') === 0) {
            throw $this->interpreter->unsupported('A filter whose name starts with tlaphp. is not modelled');
        }
        if (isset($this->userFilters[$filter])) {
            return $this->userFilters[$filter] . $filter;
        }
        for ($start = $filter; ($at = strrpos($start, '.')) !== false;) {
            $start = substr($start, 0, $at);
            if (isset($this->userFilters["{$start}.*"])) {
                return $this->userFilters["{$start}.*"] . $filter;
            }
        }
        return null;
    }

    /** @return array{self, string, string} whose filter it is, its class and the name the program uses */
    public static function readFilter(string $filter): array
    {
        [, $number, $rest] = explode('.', $filter, 3);
        return [self::$filters[(int) $number][0]->get() ?? throw new \LogicException($filter), self::$filters[(int) $number][1], $rest];
    }

    private function wrapBucket(?object $bucket): ?Obj
    {
        if ($bucket === null) {
            return null;
        }
        $properties = get_object_vars($bucket);
        return $this->interpreter->make($this->interpreter->need(PHP_VERSION_ID >= 80400 ? 'StreamBucket' : 'stdClass'), $properties);
    }

    /** @param list<mixed> $args */
    private function giveBucket(string $name, array $args): mixed
    {
        $isOfPhp = PHP_VERSION_ID >= 80400;
        if (!$args[1] instanceof Obj || ($isOfPhp && $args[1]->class !== 'StreamBucket')) {
            throw $this->interpreter->error('TypeError', "{$name}(): Argument #2 (\$bucket) must be of type " . ($isOfPhp ? 'StreamBucket' : 'object') . ', ' . Types::nameOf($args[1] ?? null) . ' given');
        }
        $bucket = $isOfPhp ? new \StreamBucket() : new \stdClass();
        foreach (array_intersect_key($args[1]->props, ['bucket' => 0, 'data' => 0, 'datalen' => 0, 'dataLength' => 0]) as $property => $value) {
            $bucket->$property = $property === 'data' ? $this->interpreter->toString($value) : $value;
        }
        return $this->host($name, [$args[0], $bucket], true);
    }
}
