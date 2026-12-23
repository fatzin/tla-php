<?php

declare(strict_types=1);

// The classes of PHP for files, directories and streams, for a program that runs as on the command line and has files
// of its own. This file is read, never executed. A scenario has those of spl.php, which know the files of a project.

namespace {

final class Directory
{
    public readonly string $path;
    public readonly mixed $handle;
    public function close(): void { \TlaPhp\file('call', 'Directory::close', 'closedir', $this->handle_('close')); }
    public function rewind(): void { \TlaPhp\file('call', 'Directory::rewind', 'rewinddir', $this->handle_('rewind')); }
    public function read(): string|false { return \TlaPhp\file('call', 'Directory::read', 'readdir', $this->handle_('read')); }
    private function __clone(): void {}
    private function handle_(string $method): mixed
    {
        $handle = isset($this->handle) ? $this->handle : null;
        if (PHP_VERSION_ID < 80500) {
            if (!isset($this->handle)) {
                throw new Error('Unable to find my handle property');
            }
            return is_resource($handle) ? $handle : throw new TypeError("Directory::{$method}(): supplied resource is not a valid Directory resource");
        }
        if (gettype($handle) === 'resource (closed)') {
            throw new TypeError("Directory::{$method}(): cannot use Directory resource after it has been closed");
        }
        return is_resource($handle) && !in_array(stream_get_meta_data($handle)['stream_type'] ?? '', ['STDIO', 'MEMORY', 'TEMP'], true) ? $handle : throw new Error('Internal directory stream has been altered');
    }
}

class php_user_filter
{
    public string $filtername = "";
    public mixed $params = "";
    public $stream = null;
    public function filter($in, $out, &$consumed, bool $closing): int { return PSFS_ERR_FATAL; }
    public function onCreate(): bool { return true; }
    public function onClose(): void {}
}

final class StreamBucket
{
    public $bucket;
    public string $data;
    public int $datalen;
    public int $dataLength;
}

class SplFileInfo implements Stringable
{
    /** How a function of PHP is called in a message, when openFile() makes the object. */
    protected static ?string $as_ = null;
    protected ?string $file_ = null;
    protected ?string $path_ = null;
    /** The path that a stream was opened with. */
    protected ?string $opened_ = null;
    private string $fileClass_ = SplFileObject::class;
    private string $infoClass_ = SplFileInfo::class;

    public function __construct(string $filename)
    {
        \TlaPhp\file('check', 'SplFileInfo::__construct', 'filename', $filename);
        $this->file_ = strlen($filename) > 1 ? (rtrim($filename, '/') ?: '/') : $filename;
        $this->path_ = substr($this->file_, 0, (int) strrpos($this->file_, '/'));
    }

    /** The path of what this is about, or an error when it has none yet. */
    protected function name_(): string { return $this->file_ ?? throw new Error('Object not initialized'); }
    protected function directory_(): string { return (string) $this->path_; }
    /** The path without that of the directory. */
    private function last_(): string
    {
        $path = $this->directory_();
        $file = $this->file_ ?? throw new Error('Object not initialized');
        return $path !== '' && strlen($path) < strlen($file) ? substr($file, strlen($path) + 1) : $file;
    }
    private function stat_(string $method, string $function): mixed { return \TlaPhp\file('throw', "SplFileInfo::{$method}", $function, $this->name_(), RuntimeException::class); }

    public function getPath(): string { return $this->directory_(); }
    public function getFilename(): string { return $this->last_(); }
    public function getExtension(): string { $name = basename($this->last_()); $at = strrpos($name, '.'); return $at === false ? '' : substr($name, $at + 1); }
    public function getBasename(string $suffix = ""): string { return basename($this->last_(), $suffix); }
    public function getPathname(): string { return (string) $this->file_; }
    public function getPerms(): int|false { return $this->stat_('getPerms', 'fileperms'); }
    public function getInode(): int|false { return $this->stat_('getInode', 'fileinode'); }
    public function getSize(): int|false { return $this->stat_('getSize', 'filesize'); }
    public function getOwner(): int|false { return $this->stat_('getOwner', 'fileowner'); }
    public function getGroup(): int|false { return $this->stat_('getGroup', 'filegroup'); }
    public function getATime(): int|false { return $this->stat_('getATime', 'fileatime'); }
    public function getMTime(): int|false { return $this->stat_('getMTime', 'filemtime'); }
    public function getCTime(): int|false { return $this->stat_('getCTime', 'filectime'); }
    public function getType(): string|false { return $this->stat_('getType', 'filetype'); }
    public function isWritable(): bool { return $this->stat_('isWritable', 'is_writable'); }
    public function isReadable(): bool { return $this->stat_('isReadable', 'is_readable'); }
    public function isExecutable(): bool { return $this->stat_('isExecutable', 'is_executable'); }
    public function isFile(): bool { return $this->stat_('isFile', 'is_file'); }
    public function isDir(): bool { return $this->stat_('isDir', 'is_dir'); }
    public function isLink(): bool { return $this->stat_('isLink', 'is_link'); }
    public function getLinkTarget(): string|false
    {
        $file = $this->name_();
        $target = $file === '' ? throw new ValueError('Filename must not be empty') : \TlaPhp\file('ask', 'readlink', $file);
        return is_array($target) ? throw new RuntimeException("Unable to read link {$file}, error: {$target[0]}") : $target;
    }
    public function getRealPath(): string|false
    {
        $file = $this->opened_ ?? $this->file_;
        return $file === null ? false : realpath($file);
    }
    /** The class that a method was given, or the one that is used without one. */
    private static function choose_(string $method, ?string $class, string $base, bool $orNull): string
    {
        if (!class_exists($class)) {
            throw new TypeError("SplFileInfo::{$method}(): Argument #1 (\$class) must be a class name derived from {$base}" . ($orNull ? ' or null' : '') . ", {$class} given");
        }
        return is_a($class, $base, true) ? $class : throw new TypeError("SplFileInfo::{$method}(): Argument #1 (\$class) must be a class name derived from {$base}" . ($orNull ? ' or null' : '') . ", {$class} given");
    }
    public function getFileInfo(?string $class = null): SplFileInfo
    {
        $class = $class === null ? $this->infoClass_ : self::choose_('getFileInfo', $class, SplFileInfo::class, true);
        return new $class($this->name_());
    }
    public function getPathInfo(?string $class = null): ?SplFileInfo
    {
        $class = $class === null ? $this->infoClass_ : self::choose_('getPathInfo', $class, SplFileInfo::class, true);
        $path = SplFileInfo::path_($this);
        return $path === '' ? null : new $class(dirname($path));
    }
    protected static function path_(SplFileInfo $info): string { return $info instanceof DirectoryIterator ? $info->entryPath_() : (string) $info->file_; }
    public function openFile(string $mode = "r", bool $useIncludePath = false, $context = null): SplFileObject
    {
        if ($this instanceof DirectoryIterator && $this->entryPath_() === '') {
            throw new RuntimeException('Could not open file');
        }
        $class = $this->fileClass_;
        if (\TlaPhp\declared_in($class, '__construct')) {
            return new $class($this->name_(), $mode);
        }
        self::$as_ = 'SplFileInfo::openFile';
        try {
            return new $class($this->name_(), $mode, $useIncludePath, $context);
        } finally {
            self::$as_ = null;
        }
    }
    public function setFileClass(string $class = SplFileObject::class): void { $this->fileClass_ = self::choose_('setFileClass', $class, SplFileObject::class, false); }
    public function setInfoClass(string $class = SplFileInfo::class): void { $this->infoClass_ = self::choose_('setInfoClass', $class, SplFileInfo::class, false); }
    protected function takeClasses_(SplFileInfo $from): void { [$this->fileClass_, $this->infoClass_] = [$from->fileClass_, $from->infoClass_]; }
    protected function getInfoClass_(): string { return $this->infoClass_; }
    public function __toString(): string { return self::path_($this); }
    public function dump_(): array
    {
        $shown = ["\0SplFileInfo\0pathName" => self::path_($this)];
        return $this->file_ === null ? $shown : $shown + ["\0SplFileInfo\0fileName" => $this->last_()];
    }
    public function __debugInfo(): array { return $this->dump_(); }
    final public function _bad_state_ex(): void { throw new Error('The parent constructor was not called: the object is in an invalid state'); }
}

class DirectoryIterator extends SplFileInfo implements SeekableIterator
{
    protected mixed $handle_ = null;
    /** What a pattern found, instead of a directory. */
    private ?array $found_ = null;
    private int $next_ = 0;
    protected string $entry_ = '';
    protected int $index_ = 0;
    protected int $flags_ = 0;

    public function __construct(string $directory) { $this->open_('DirectoryIterator', $directory, FilesystemIterator::CURRENT_AS_SELF); }

    protected function open_(string $class, string $directory, int $flags): void
    {
        \TlaPhp\file('check', "{$class}::__construct", $class === 'GlobIterator' ? 'pattern' : 'directory', $directory);
        if ($directory === '') {
            throw new ValueError("{$class}::__construct(): Argument #1 (\$" . ($class === 'GlobIterator' ? 'pattern' : 'directory') . ') must not be empty');
        }
        if ($this->path_ !== null) {
            throw new Error('Directory object is already initialized');
        }
        $this->flags_ = $flags;
        $this->begin_($class, $directory);
    }
    private function begin_(string $class, string $directory): void
    {
        $this->path_ = strlen($directory) > 1 && $directory[-1] === '/' ? substr($directory, 0, -1) : $directory;
        if (str_starts_with($directory, 'glob://')) {
            $this->found_ = \TlaPhp\file('throw', "{$class}::__construct", 'glob', substr($directory, 7), UnexpectedValueException::class) ?: [];
        } else {
            $this->handle_ = \TlaPhp\file('throw', "{$class}::__construct", 'opendir', $directory, UnexpectedValueException::class);
            if ($this->handle_ === false) {
                $this->handle_ = null;
                throw new UnexpectedValueException("Failed to open directory \"{$directory}\"");
            }
        }
        $this->step_();
    }
    public function count_(): int { return $this->found_ === null ? throw new Error('GlobIterator is not initialized') : count($this->found_); }
    protected function read_(): void
    {
        $this->file_ = null;
        if ($this->found_ !== null) {
            $this->entry_ = isset($this->found_[$this->next_]) ? basename($this->found_[$this->next_]) : '';
            $this->next_++;
        } else {
            $entry = $this->handle_ === null ? false : \TlaPhp\file('call', 'DirectoryIterator::next', 'readdir', $this->handle_);
            $this->entry_ = $entry === false ? '' : $entry;
        }
    }
    /** Reads the next name that the flags do not leave out. */
    protected function step_(): void
    {
        do {
            $this->read_();
        } while (($this->flags_ & FilesystemIterator::SKIP_DOTS) !== 0 && ($this->entry_ === '.' || $this->entry_ === '..'));
    }
    protected function restart_(): void
    {
        $this->index_ = $this->next_ = 0;
        $this->handle_ === null || rewinddir($this->handle_);
    }
    protected function check_(): void
    {
        if ($this->handle_ === null && $this->found_ === null) {
            throw new Error('Object not initialized');
        }
    }
    protected function directory_(): string
    {
        if ($this->found_ === null) {
            return (string) $this->path_;
        }
        $one = $this->found_[$this->next_ - 1] ?? '';
        return substr($one, 0, (int) strrpos($one, '/'));
    }
    protected function name_(): string
    {
        $path = $this->directory_();
        return $this->file_ ??= $path === '' ? $this->entry_ : "{$path}/{$this->entry_}";
    }
    public function entryPath_(): string { return $this->entry_ === '' ? '' : $this->name_(); }

    public function getPathname(): string { return $this->entryPath_(); }
    public function getFilename(): string { $this->check_(); return $this->entry_; }
    public function getExtension(): string { $this->check_(); $name = basename($this->entry_); $at = strrpos($name, '.'); return $at === false ? '' : substr($name, $at + 1); }
    public function getBasename(string $suffix = ""): string { $this->check_(); return basename($this->entry_, $suffix); }
    public function getRealPath(): string|false { return $this->entry_ === '' && $this->file_ === null ? false : ($this->name_() === '' ? getcwd() : realpath($this->name_())); }
    public function isDot(): bool { $this->check_(); return $this->entry_ === '.' || $this->entry_ === '..'; }
    public function rewind(): void { $this->check_(); $this->restart_(); $this->read_(); }
    public function valid(): bool { $this->check_(); return $this->entry_ !== ''; }
    public function key(): mixed { $this->check_(); return $this->index_; }
    public function current(): mixed { $this->check_(); return $this; }
    public function next(): void { $this->check_(); $this->index_++; $this->step_(); }
    public function seek(int $offset): void
    {
        $this->check_();
        if ($this->index_ > $offset) {
            $this->rewind();
        }
        while ($this->index_ < $offset) {
            if (!$this->valid()) {
                throw new OutOfBoundsException("Seek position {$offset} is out of range");
            }
            $this->next();
        }
    }
    public function __toString(): string { $this->check_(); return $this->entry_; }
    public function __clone(): void
    {
        [$path, $index] = [$this->path_, $this->index_];
        [$this->handle_, $this->found_, $this->next_, $this->file_] = [null, null, 0, null];
        if ($path !== null) {
            $this->begin_('DirectoryIterator', $path);
            for ($at = 0; $at < $index; $at++) {
                $this->step_();
            }
        }
    }
    public function dump_(): array
    {
        return parent::dump_() + ["\0DirectoryIterator\0glob" => $this->found_ === null ? false : $this->path_, "\0RecursiveDirectoryIterator\0subPathName" => $this instanceof RecursiveDirectoryIterator ? $this->getSubPath() : ''];
    }
}

class FilesystemIterator extends DirectoryIterator
{
    public const int CURRENT_MODE_MASK = 240;
    public const int CURRENT_AS_PATHNAME = 32;
    public const int CURRENT_AS_FILEINFO = 0;
    public const int CURRENT_AS_SELF = 16;
    public const int KEY_MODE_MASK = 3840;
    public const int KEY_AS_PATHNAME = 0;
    public const int FOLLOW_SYMLINKS = 16384;
    public const int KEY_AS_FILENAME = 256;
    public const int NEW_CURRENT_AND_KEY = 256;
    public const int OTHER_MODE_MASK = 28672;
    public const int SKIP_DOTS = 4096;
    public const int UNIX_PATHS = 8192;

    public function __construct(string $directory, int $flags = FilesystemIterator::KEY_AS_PATHNAME | FilesystemIterator::CURRENT_AS_FILEINFO | FilesystemIterator::SKIP_DOTS) { $this->open_('FilesystemIterator', $directory, $flags); }
    public function rewind(): void { $this->restart_(); $this->step_(); }
    public function key(): string { return ($this->flags_ & self::KEY_AS_FILENAME) !== 0 ? $this->entry_ : $this->name_(); }
    public function current(): string|SplFileInfo|FilesystemIterator
    {
        if (($this->flags_ & self::CURRENT_MODE_MASK) === self::CURRENT_AS_PATHNAME) {
            return $this->name_();
        }
        if (($this->flags_ & self::CURRENT_MODE_MASK) !== self::CURRENT_AS_FILEINFO) {
            return $this;
        }
        if ($this->entry_ === '') {
            throw new RuntimeException('Could not open file');
        }
        $class = $this->getInfoClass_();
        return new $class($this->name_());
    }
    public function getFlags(): int { return $this->flags_ & (self::KEY_MODE_MASK | self::CURRENT_MODE_MASK | self::OTHER_MODE_MASK); }
    public function setFlags(int $flags): void
    {
        $mask = self::KEY_MODE_MASK | self::CURRENT_MODE_MASK | self::OTHER_MODE_MASK;
        $this->flags_ = ($this->flags_ & ~$mask) | ($flags & $mask);
    }
}

class RecursiveDirectoryIterator extends FilesystemIterator implements RecursiveIterator
{
    private ?string $sub_ = null;
    public function __construct(string $directory, int $flags = FilesystemIterator::KEY_AS_PATHNAME | FilesystemIterator::CURRENT_AS_FILEINFO) { $this->open_('RecursiveDirectoryIterator', $directory, $flags); }
    public function hasChildren(bool $allowLinks = false): bool
    {
        if ($this->entry_ === '' || $this->entry_ === '.' || $this->entry_ === '..') {
            return false;
        }
        $file = $this->name_();
        return is_link($file) ? ($allowLinks || ($this->flags_ & self::FOLLOW_SYMLINKS) !== 0) && is_dir($file) : is_dir($file);
    }
    public function getChildren(): RecursiveDirectoryIterator
    {
        $children = new static($this->name_(), $this->flags_);
        $children->sub_ = $this->sub_ === null || $this->sub_ === '' ? $this->entry_ : "{$this->sub_}/{$this->entry_}";
        $children->takeClasses_($this);
        return $children;
    }
    public function getSubPath(): string { return (string) $this->sub_; }
    public function getSubPathname(): string { return $this->sub_ === null ? $this->entry_ : "{$this->sub_}/{$this->entry_}"; }
}

class GlobIterator extends FilesystemIterator implements Countable
{
    public function __construct(string $pattern, int $flags = FilesystemIterator::KEY_AS_PATHNAME | FilesystemIterator::CURRENT_AS_FILEINFO) { $this->open_('GlobIterator', str_starts_with($pattern, 'glob://') || $pattern === '' ? $pattern : "glob://{$pattern}", $flags); }
    public function count(): int { return $this->count_(); }
    private function __clone(): void {}
}

class SplFileObject extends SplFileInfo implements RecursiveIterator, SeekableIterator
{
    public const int DROP_NEW_LINE = 1;
    public const int READ_AHEAD = 2;
    public const int SKIP_EMPTY = 4;
    public const int READ_CSV = 8;
    private mixed $stream_ = null;
    private string $mode_ = 'r';
    private int $flags_ = 0;
    private ?string $current_ = null;
    private ?array $row_ = null;
    private int $line_ = 0;
    private int $most_ = 0;
    private array $csv_ = [',', '"', '\\'];
    private bool $isEscapeDefault_ = true;
    private bool $isOverridden_ = false;

    public function __construct(string $filename, string $mode = "r", bool $useIncludePath = false, $context = null)
    {
        $as = SplFileInfo::$as_ ?? 'SplFileObject::__construct';
        SplFileInfo::$as_ = null;
        \TlaPhp\file('check', $as, 'filename', $filename);
        $this->open_($as, $filename, $mode, $useIncludePath, $context);
        $opened = strlen($this->opened_) > 1 && $this->opened_[-1] === '/' ? substr($this->opened_, 0, -1) : $this->opened_;
        $this->path_ = substr($opened, 0, (int) strrpos($opened, '/'));
    }
    protected function open_(string $as, string $filename, string $mode, bool $useIncludePath, mixed $context): void
    {
        if ($this->stream_ !== null) {
            throw new Error('Cannot call constructor twice');
        }
        if (@is_dir($filename)) {
            throw new LogicException('Cannot use SplFileObject with directories');
        }
        $stream = \TlaPhp\file('open', $as, 'fopen', $filename, RuntimeException::class, $mode, $useIncludePath, $context);
        if ($stream === false) {
            throw new RuntimeException("Cannot open file '{$filename}'");
        }
        $this->stream_ = $stream;
        \TlaPhp\file('hold', $stream);
        $this->mode_ = $mode;
        $this->file_ = strlen($filename) > 1 && $filename[-1] === '/' ? substr($filename, 0, -1) : $filename;
        $this->opened_ = $useIncludePath ? (stream_resolve_include_path($filename) ?: $filename) : $filename;
        $this->isOverridden_ = \TlaPhp\declared_in(static::class, 'getCurrentLine');
    }
    private function __clone(): void {}
    private function check_(bool $needsFile = true): void
    {
        if ($this->stream_ === null) {
            // Only a call of the method by its name looks at the object first.
            $isReflected = ((new Error())->getTrace()[0]['class'] ?? '') === 'ReflectionMethod';
            if (!$isReflected || $needsFile) {
                throw new Error($isReflected ? 'Object not initialized' : 'The parent constructor was not called: the object is in an invalid state');
            }
        }
    }
    private function free_(): void { $this->current_ = $this->row_ = null; }

    private function readRaw_(bool $isSilent, int $more, bool $isCsv): bool
    {
        $this->free_();
        if (feof($this->stream_)) {
            return $isSilent ? false : throw new RuntimeException("Cannot read from file {$this->file_}");
        }
        $line = $this->most_ > 0 ? fgets($this->stream_, $this->most_ + 1) : fgets($this->stream_);
        if ($line !== false && !$isCsv && ($this->flags_ & self::DROP_NEW_LINE) !== 0 && str_ends_with($line, "\n")) {
            $line = substr($line, 0, str_ends_with($line, "\r\n") ? -2 : -1);
        }
        if ($line === false && PHP_VERSION_ID >= 80600) {
            // The end is no empty line any more.
            return $isSilent ? false : throw new RuntimeException("Cannot read from file {$this->file_}");
        }
        $this->current_ = $line === false ? '' : $line;
        $this->line_ += $more;
        return true;
    }
    private function isEmpty_(): bool
    {
        return $this->current_ === '' || (($this->flags_ & 9) === 9 && ($this->current_ === "\n" || $this->current_ === "\r\n"));
    }
    private function readRow_(string $separator, string $enclosure, string $escape, bool $isSilent): bool
    {
        do {
            $at = ftell($this->stream_);
            if (!$this->readRaw_($isSilent, $this->current_ === null ? 0 : 1, true)) {
                return false;
            }
        } while ($this->isEmpty_() && ($this->flags_ & self::SKIP_EMPTY) !== 0);
        // A field between quotes may go on in the next lines.
        $isOpen = $this->most_ === 0 && $at !== false && str_contains($this->current_, $enclosure) && fseek($this->stream_, $at) === 0;
        $row = $isOpen ? fgetcsv($this->stream_, null, $separator, $enclosure, $escape) : str_getcsv(rtrim($this->current_, "\r\n"), $separator, $enclosure, $escape);
        $this->row_ = $row === false ? [null] : $row;
        return true;
    }
    private function readOnce_(bool $isSilent): bool
    {
        if (($this->flags_ & self::READ_CSV) !== 0) {
            return $this->readRow_(...[...$this->csv_, $isSilent]);
        }
        if (!$this->isOverridden_) {
            return $this->readRaw_($isSilent, $this->current_ === null ? 0 : 1, false);
        }
        $this->free_();
        if (feof($this->stream_)) {
            return $isSilent ? false : throw new RuntimeException("Cannot read from file {$this->file_}");
        }
        $line = $this->getCurrentLine();
        if (!is_string($line)) {
            throw new TypeError(static::class . '::getCurrentLine(): Return value must be of type string, ' . get_debug_type($line) . ' returned');
        }
        if ($this->current_ !== null || $this->row_ !== null) {
            $this->line_++;
        }
        $this->free_();
        $this->current_ = $line;
        return true;
    }
    private function readLine_(bool $isSilent): bool
    {
        $isRead = $this->readOnce_($isSilent);
        while (($this->flags_ & self::SKIP_EMPTY) !== 0 && $isRead && $this->isEmpty_()) {
            $this->free_();
            $isRead = $this->readOnce_($isSilent);
        }
        return $isRead;
    }
    private function restart_(): void
    {
        $this->check_();
        if (!rewind($this->stream_)) {
            throw new RuntimeException("Cannot rewind file {$this->file_}");
        }
        $this->free_();
        $this->line_ = 0;
        if (($this->flags_ & self::READ_AHEAD) !== 0) {
            $this->readLine_(true);
        }
    }

    public function rewind(): void { $this->restart_(); }
    public function eof(): bool { $this->check_(); return feof($this->stream_); }
    public function valid(): bool
    {
        $this->check_(false);
        return ($this->flags_ & self::READ_AHEAD) !== 0 ? $this->current_ !== null || $this->row_ !== null : $this->stream_ !== null && !feof($this->stream_);
    }
    /** The line that was read and not given yet, or the next one. PHP 8.6 does not keep it. */
    private function takeLine_(): string
    {
        $this->check_();
        if (PHP_VERSION_ID < 80600) {
            $this->readRaw_(false, 1, false);
            return $this->current_;
        }
        if ($this->current_ !== null) {
            $this->line_++;
        } else {
            $this->readRaw_(true, 1, false);
        }
        $line = $this->current_ ?? '';
        $this->free_();
        return $line;
    }
    public function fgets(): string { return $this->takeLine_(); }
    public function fread(int $length): string|false
    {
        $this->check_();
        return $length <= 0 ? throw new ValueError('SplFileObject::fread(): Argument #1 ($length) must be greater than 0') : \TlaPhp\file('call', 'SplFileObject::fread', 'fread', $this->stream_, $length);
    }
    private function age_(string $method): void
    {
        PHP_VERSION_ID >= 80600 && \TlaPhp\deprecated("Method SplFileObject::{$method}() is deprecated since 8.6");
    }
    /** The characters of a call, with those of the object where it gives none. */
    private function control_(string $method, int $first, int $given, string $separator, string $enclosure, string $escape, bool $sets = false): array
    {
        foreach ([$separator, $enclosure] as $index => $character) {
            if ($given > $index && strlen($character) !== 1) {
                throw new ValueError("SplFileObject::{$method}(): Argument #" . ($first + $index) . ' ($' . ['separator', 'enclosure'][$index] . ') must be a single character');
            }
        }
        if ($given < 3) {
            if ($sets ? PHP_VERSION_ID >= 80400 : $this->isEscapeDefault_ && PHP_VERSION_ID >= 80400) {
                \TlaPhp\deprecated("SplFileObject::{$method}(): the \$escape parameter must be provided" . ($sets ? '' : ',') . ' as its default value will change' . ($sets ? '' : ', either explicitly or via SplFileObject::setCsvControl()'));
            }
        } elseif (strlen($escape) > 1) {
            throw new ValueError("SplFileObject::{$method}(): Argument #" . ($first + 2) . ' ($escape) must be empty or a single character');
        }
        return [$given > 0 ? $separator : $this->csv_[0], $given > 1 ? $enclosure : $this->csv_[1], $given > 2 ? $escape : $this->csv_[2]];
    }
    public function fgetcsv(string $separator = ",", string $enclosure = "\"", string $escape = "\\"): array|false
    {
        $this->check_();
        $this->age_('fgetcsv');
        return $this->readRow_(...[...$this->control_('fgetcsv', 1, func_num_args(), $separator, $enclosure, $escape), true]) ? $this->row_ : false;
    }
    public function fputcsv(array $fields, string $separator = ",", string $enclosure = "\"", string $escape = "\\", string $eol = "\n"): int|false
    {
        $this->check_();
        $this->age_('fputcsv');
        return \TlaPhp\file('call', 'SplFileObject::fputcsv', 'fputcsv', $this->stream_, $fields, ...[...$this->control_('fputcsv', 2, func_num_args() - 1, $separator, $enclosure, $escape), $eol]);
    }
    public function setCsvControl(string $separator = ",", string $enclosure = "\"", string $escape = "\\"): void
    {
        $this->check_(false);
        $this->age_('setCsvControl');
        $this->control_('setCsvControl', 1, func_num_args(), $separator, $enclosure, $escape, true);
        $this->isEscapeDefault_ = $this->isEscapeDefault_ && func_num_args() < 3;
        $this->csv_ = [$separator, $enclosure, $escape];
    }
    public function getCsvControl(): array { $this->check_(false); $this->age_('getCsvControl'); return $this->stream_ === null ? ['', '', ''] : $this->csv_; }
    public function flock(int $operation, &$wouldBlock = null): bool
    {
        $this->check_();
        if (!in_array($operation & 3, [LOCK_SH, LOCK_EX, LOCK_UN], true)) {
            throw new ValueError('SplFileObject::flock(): Argument #1 ($operation) must be one of LOCK_SH, LOCK_EX, or LOCK_UN');
        }
        return flock($this->stream_, $operation, $wouldBlock);
    }
    public function fflush(): bool { $this->check_(); return fflush($this->stream_); }
    public function ftell(): int|false { $this->check_(); return ftell($this->stream_); }
    public function fseek(int $offset, int $whence = SEEK_SET): int { $this->check_(); $this->free_(); return fseek($this->stream_, $offset, $whence); }
    public function fgetc(): string|false
    {
        $this->check_();
        $this->free_();
        $character = fgetc($this->stream_);
        $this->line_ += $character === "\n" ? 1 : 0;
        return $character;
    }
    public function fpassthru(): int { $this->check_(); return fpassthru($this->stream_); }
    public function fscanf(string $format, mixed &...$vars): array|int|null
    {
        $this->check_();
        $this->readRaw_(false, $this->current_ === null ? 0 : 1, false);
        return sscanf($this->current_, $format, ...$vars);
    }
    public function fwrite(string $data, ?int $length = null): int|false
    {
        $this->check_();
        $data = $length === null ? $data : ($length < 0 ? '' : substr($data, 0, $length));
        return $data === '' ? 0 : \TlaPhp\file('call', 'SplFileObject::fwrite', 'fwrite', $this->stream_, $data);
    }
    public function fstat(): array { $this->check_(); return fstat($this->stream_); }
    public function ftruncate(int $size): bool
    {
        $this->check_();
        if ($size < 0) {
            throw new ValueError('SplFileObject::ftruncate(): Argument #1 ($size) must be greater than or equal to 0');
        }
        return \TlaPhp\file('truncates', $this->stream_) ? \TlaPhp\file('call', 'SplFileObject::ftruncate', 'ftruncate', $this->stream_, $size) : throw new LogicException("Can't truncate file {$this->file_}");
    }
    public function current(): string|array|false
    {
        $this->check_();
        if ($this->current_ === null && $this->row_ === null) {
            $this->readLine_(true);
        }
        return $this->current_ !== null && (($this->flags_ & self::READ_CSV) === 0 || $this->row_ === null) ? $this->current_ : ($this->row_ ?? false);
    }
    public function key(): int { $this->check_(false); return $this->line_; }
    public function next(): void
    {
        $this->check_();
        if (PHP_VERSION_ID >= 80600 && $this->current_ === null && $this->row_ === null && !$this->readLine_(true)) {
            return;
        }
        $this->free_();
        if (($this->flags_ & self::READ_AHEAD) !== 0) {
            $this->readLine_(true);
        }
        $this->line_++;
    }
    public function setFlags(int $flags): void { $this->check_(false); $this->flags_ = $flags; }
    public function getFlags(): int { $this->check_(false); return $this->flags_ & 15; }
    public function setMaxLineLen(int $maxLength): void { $this->check_(false); $this->most_ = $maxLength < 0 ? throw new ValueError('SplFileObject::setMaxLineLen(): Argument #1 ($maxLength) must be greater than or equal to 0') : $maxLength; }
    public function getMaxLineLen(): int { $this->check_(false); return $this->most_; }
    public function hasChildren(): false { $this->check_(false); return false; }
    public function getChildren(): null { $this->check_(false); return null; }
    public function seek(int $line): void
    {
        $this->check_();
        if ($line < 0) {
            throw new ValueError('SplFileObject::seek(): Argument #1 ($line) must be greater than or equal to 0');
        }
        $this->restart_();
        for ($at = 0; $at < $line; $at++) {
            if (!$this->readLine_(true)) {
                if (PHP_VERSION_ID < 80600) {
                    return;
                }
                break;
            }
        }
        if ($line > 0 && ($this->flags_ & self::READ_AHEAD) === 0) {
            $this->line_++;
            $this->free_();
        }
    }
    public function getCurrentLine(): string { return $this->takeLine_(); }
    public function __toString(): string
    {
        $this->check_();
        if ($this->current_ === null) {
            $this->readLine_(PHP_VERSION_ID >= 80600);
        }
        return $this->current_ ?? '';
    }
    public function dump_(): array
    {
        return parent::dump_() + ["\0SplFileObject\0openMode" => $this->mode_, "\0SplFileObject\0delimiter" => $this->csv_[0], "\0SplFileObject\0enclosure" => $this->csv_[1]];
    }
}

class SplTempFileObject extends SplFileObject
{
    public function __construct(int $maxMemory = 2 * 1024 * 1024)
    {
        $this->open_('SplTempFileObject::__construct', $maxMemory < 0 ? 'php://memory' : (func_num_args() > 0 ? "php://temp/maxmemory:{$maxMemory}" : 'php://temp'), 'wb', false, null);
        $this->path_ = '';
    }
}

}
