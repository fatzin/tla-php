<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** What the host opens for a protocol that the program registered. It hands each call to the object of the program. */
class UserStream
{
    /** The class of the object that was asked last, for the messages of the host. */
    public static string $last = '';
    /** The method that it lacks, if that is why it could not be opened. */
    public static ?string $lacks = null;
    /** Whether no object could be made of the class. */
    public static bool $isBroken = false;
    /** @var resource|null */
    public $context;
    private ?Obj $object = null;
    private ?Disk $disk = null;

    public function getObject(): ?Obj
    {
        return $this->object;
    }

    /** Makes the object, and says what the program calls the path. */
    private function begin(string $path): string
    {
        [$this->disk, $path] = Disk::read($path);
        $protocol = substr($path, 0, (int) strpos($path, '://'));
        $interpreter = $this->disk->getInterpreter();
        $class = $interpreter->need($this->disk->findWrapper($protocol));
        self::$last = $class->name;
        self::$isBroken = $class->isAbstract() || !$class->node instanceof \PhpParser\Node\Stmt\Class_;
        if (self::$isBroken) {
            return $path;
        }
        $this->object = $interpreter->allocate($class);
        if (isset($class->properties['context']) || $this->context !== null) {
            $interpreter->setProperty($this->object, 'context', $this->context, null);
        }
        if ($class->getMethod('__construct') !== null) {
            $interpreter->callMethod($this->object, '__construct');
        }
        return str_starts_with($path, 'file://=') ? substr($path, strlen('file://=')) : $path;
    }

    private function has(string $method): bool
    {
        if ($this->object === null || $this->disk === null || $this->disk->isOver) {
            return false;
        }
        $class = $this->disk->getInterpreter()->classOf($this->object);
        self::$last = $class->name;
        return $class->getMethod($method) !== null || $class->getMethod('__call') !== null;
    }

    /**
     * @param array<int, mixed> $args
     * @param string|null $more what PHP adds when there is no such method, or null when it says nothing then
     */
    protected function ask(string $method, array $args = [], ?string $more = ''): mixed
    {
        if (!$this->has($method) || $this->object === null) {
            if ($more !== null && $this->disk?->isOver === false) {
                $this->disk->complain(self::$last . "::{$method} is not implemented!{$more}");
            }
            return false;
        }
        $interpreter = $this->disk?->getInterpreter();
        return $interpreter?->withoutLimit(fn () => $interpreter->callMethod($this->object, $method, $args));
    }

    public function canTruncate(): bool
    {
        return $this->has('stream_truncate');
    }

    protected function isTrue(mixed $value): bool
    {
        return $this->disk?->getInterpreter()->isTruthy($value) ?? false;
    }

    /** @param array<int, mixed> $args */
    private function start(string $method, array $args): bool
    {
        self::$lacks = null;
        if (!$this->has($method)) {
            self::$lacks = $method;
            return false;
        }
        return $this->isTrue($this->ask($method, $args));
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        $path = $this->begin($path);
        $args = [$path, $mode, $options];
        $args[] = &$opened;
        return $this->start('stream_open', $args);
    }

    public function dir_opendir(string $path, int $options): bool
    {
        return $this->start('dir_opendir', [$this->begin($path), $options]);
    }

    public function stream_read(int $length): mixed
    {
        $text = $this->ask('stream_read', [$length]);
        return $text === false ? false : $this->disk?->getInterpreter()->toString($text);
    }

    public function stream_eof(): bool
    {
        if ($this->disk?->isAsking !== false) {
            return false;
        }
        return $this->has('stream_eof') ? $this->isTrue($this->ask('stream_eof')) : !$this->isTrue($this->ask('stream_eof', [], ' Assuming EOF'));
    }

    public function stream_write(string $text): mixed
    {
        return $this->ask('stream_write', [$text]);
    }

    public function stream_flush(): bool
    {
        return $this->isTrue($this->ask('stream_flush', [], null));
    }

    public function stream_close(): void
    {
        $this->ask('stream_close', [], null);
    }

    public function stream_tell(): mixed
    {
        return $this->ask('stream_tell');
    }

    public function stream_stat(): mixed
    {
        return $this->ask('stream_stat');
    }

    public function stream_lock(int $operation): mixed
    {
        // Without an operation PHP only asks whether it can be locked.
        return $operation === 0 && !$this->has('stream_lock') ? true : $this->ask('stream_lock', [$operation]);
    }

    public function stream_truncate(int $size): mixed
    {
        return $this->ask('stream_truncate', [$size]);
    }

    public function stream_set_option(int $option, int $first, ?int $second): mixed
    {
        return $this->ask('stream_set_option', [$option, $first, $second]);
    }

    public function stream_cast(int $as): mixed
    {
        $given = $this->ask('stream_cast', [$as], $this->disk?->isAskingForTerminal() === true ? null : '');
        if ($given === false || $this->disk === null) {
            return false;
        }
        $isStream = is_resource($given) && get_resource_type($given) === 'stream';
        if (!$isStream || (stream_get_meta_data($given)['wrapper_data'] ?? null) === $this) {
            $this->disk->complain(self::$last . '::stream_cast must ' . ($isStream ? 'not return itself' : 'return a stream resource'));
            return false;
        }
        return $given;
    }

    public function dir_readdir(): mixed
    {
        return $this->ask('dir_readdir');
    }

    public function dir_rewinddir(): mixed
    {
        return $this->ask('dir_rewinddir', [], null);
    }

    public function dir_closedir(): mixed
    {
        return $this->ask('dir_closedir', [], null);
    }

    public function unlink(string $path): bool
    {
        return $this->ask('unlink', [$this->begin($path)]) === true;
    }

    public function rename(string $from, string $to): bool
    {
        return $this->ask('rename', [$this->begin($from), preg_replace('~^file://=~', '', Disk::read($to)[1])]) === true;
    }

    public function mkdir(string $path, int $mode, int $options): bool
    {
        return $this->ask('mkdir', [$this->begin($path), $mode, $options]) === true;
    }

    public function rmdir(string $path, int $options): bool
    {
        return $this->ask('rmdir', [$this->begin($path), $options]) === true;
    }

    public function stream_metadata(string $path, int $option, mixed $value): bool
    {
        return $this->ask('stream_metadata', [$this->begin($path), $option, $value]) === true;
    }

    public function url_stat(string $path, int $flags): mixed
    {
        return $this->ask('url_stat', [$this->begin($path), $flags]);
    }
}
