<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/**
 * What PHP says of processes and of the user before it starts anything. Arguments that it refuses get its answer, and
 * where it would start a program this stops: nothing is ever started.
 *
 * Each public method has the name and the parameters of a function of PHP.
 */
final class Processes
{
    private const string FUNCTIONS = 'system passthru popen pclose proc_open proc_close proc_terminate proc_get_status posix_getppid posix_getegid posix_getgroups posix_getlogin posix_getpgrp posix_getpgid posix_getsid posix_uname posix_times posix_ctermid posix_getgrnam posix_getgrgid posix_getpwnam posix_getpwuid posix_getrlimit posix_get_last_error posix_errno posix_strerror posix_sysconf';

    public function __construct(private readonly Interpreter $interpreter, private readonly Disk $disk)
    {
    }

    public static function has(string $name): bool
    {
        return str_contains(' ' . self::FUNCTIONS . ' ', " {$name} ");
    }

    /** @return list<string> */
    public static function getFunctions(): array
    {
        return explode(' ', self::FUNCTIONS);
    }

    /** @return list<string> what the host is asked, which only tells */
    public static function getQuestions(): array
    {
        return [...array_values(array_filter(self::getFunctions(), self::isQuestion(...))), 'posix_getpid', 'posix_getuid', 'posix_geteuid', 'posix_getgid'];
    }

    /** What the host is asked, which only tells. */
    private static function isQuestion(string $name): bool
    {
        return str_starts_with($name, 'posix_') && self::has($name);
    }

    public static function reflect(string $name): ?\ReflectionFunctionAbstract
    {
        return !self::isQuestion($name) ? new \ReflectionMethod(self::class, $name) : (function_exists($name) ? new \ReflectionFunction($name) : null);
    }

    /** @param list<mixed> $args */
    public function call(string $name, array $args): mixed
    {
        if (self::isQuestion($name)) {
            return $name(...$args);
        }
        return self::has($name) ? $this->$name(...$args) : throw new \LogicException($name);
    }

    private function stop(string $name): never
    {
        throw $this->interpreter->unsupported("{$name}() runs a program outside of PHP, which is not modelled");
    }

    private function error(string $message, string $class = 'ValueError'): \Throwable
    {
        return $this->interpreter->error($class, $message);
    }

    /** Of exec(), shell_exec() and the like. */
    public function checkCommand(string $name, string $command): void
    {
        if (str_contains($command, "\0")) {
            throw $this->error("{$name}(): Argument #1 (\$command) must not contain any null bytes");
        }
        if ($command === '') {
            throw $this->error("{$name}(): Argument #1 (\$command) " . (PHP_VERSION_ID < 80400 ? 'cannot' : 'must not') . ' be empty');
        }
    }

    public function system(string $command, mixed &$result_code = null): string|false|null
    {
        $this->checkCommand('system', $command);
        $this->stop('system');
    }

    public function passthru(string $command, mixed &$result_code = null): false|null
    {
        $this->checkCommand('passthru', $command);
        $this->stop('passthru');
    }

    public function popen(string $command, string $mode): mixed
    {
        if (str_contains($command, "\0")) {
            throw $this->error('popen(): Argument #1 ($command) must not contain any null bytes');
        }
        if ($mode !== '' && !in_array($mode, ['r', 'rb', 'w', 'wb'], true)) {
            throw $this->error('popen(): Argument #2 ($mode) must be one of "r", "rb", "w", or "wb"');
        }
        $this->stop('popen');
    }

    /** @param resource $handle */
    public function pclose($handle): int
    {
        if (!is_resource($handle)) {
            throw $this->error(PHP_VERSION_ID < 80500 ? 'pclose(): supplied resource is not a valid stream resource' : 'pclose(): Argument #1 ($handle) must be an open stream resource', 'TypeError');
        }
        return $this->disk->call('fclose', [$handle], true, 'pclose') === true ? 0 : -1; // popen() opened nothing
    }

    /**
     * @param array<mixed>|string $command
     * @param array<mixed> $descriptor_spec
     * @param array<mixed>|null $env_vars
     * @param array<mixed>|null $options
     */
    public function proc_open(array|string $command, array $descriptor_spec, mixed &$pipes, ?string $cwd = null, ?array $env_vars = null, ?array $options = null): mixed
    {
        if ($command === []) {
            throw $this->error('proc_open(): Argument #1 ($command) must ' . (PHP_VERSION_ID < 80500 ? 'have at least one element' : 'not be empty'));
        }
        foreach (is_array($command) ? array_values($command) : [] as $index => $word) {
            $word = $this->interpreter->toString($word);
            if (str_contains($word, "\0")) {
                throw $this->error('Command array element ' . ($index + 1) . ' contains a null byte');
            }
            if ($index === 0 && $word === '') {
                throw $this->error('First element must contain a non-empty program name');
            }
        }
        $known = [];
        foreach ($descriptor_spec as $index => $item) {
            if (is_string($index)) {
                throw $this->error('proc_open(): Argument #2 ($descriptor_spec) must be an integer indexed array');
            }
            if (!is_array($item) && gettype($item) !== 'resource' && gettype($item) !== 'resource (closed)') {
                throw $this->error('proc_open(): Argument #2 ($descriptor_spec) must only contain arrays and streams');
            }
            if (!(is_array($item) ? $this->checkPipe($item, $known) : $this->checkStream($item))) {
                return false;
            }
            $known[$index] = true;
        }
        $this->stop('proc_open');
    }

    /**
     * @param array<mixed> $item
     * @param array<int, true> $known those that came before
     */
    private function checkPipe(array $item, array $known): bool
    {
        $kind = array_key_exists(0, $item) ? $this->interpreter->toString($item[0]) : throw $this->error('Missing handle qualifier');
        if ($kind === 'pipe') {
            return array_key_exists(1, $item) ? true : throw $this->error("Missing mode parameter for 'pipe'");
        }
        if ($kind === 'file') {
            $path = array_key_exists(1, $item) ? $this->interpreter->toString($item[1]) : throw $this->error("Missing file name parameter for 'file'");
            $mode = array_key_exists(2, $item) ? $this->interpreter->toString($item[2]) : throw $this->error("Missing mode parameter for 'file'");
            return $this->disk->call('fopen', [$path, $mode], true, 'proc_open') !== false;
        }
        if ($kind === 'redirect') {
            $target = array_key_exists(1, $item) ? $item[1] : throw $this->error('Missing redirection target');
            if (!is_int($target)) {
                throw $this->error('Redirection target must be of type int, ' . Types::nameOf($target) . ' given');
            }
            if (!isset($known[$target]) && ($target < 0 || $target > 2)) {
                $this->disk->complain("Redirection target {$target} not found");
                return false;
            }
            return true;
        }
        if ($kind === 'null' || $kind === 'pty' || $kind === 'socket') {
            return true;
        }
        $this->disk->complain("{$kind} is not a valid descriptor spec/mode");
        return false;
    }

    private function checkStream(mixed $stream): bool
    {
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw $this->error('proc_open(): supplied resource is not a valid stream resource', 'TypeError');
        }
        $about = stream_get_meta_data($stream);
        $type = $about['stream_type'];
        $wrapper = $about['wrapper_data'] ?? null;
        if ($wrapper instanceof UserStream) {
            fflush($stream);
            if ($wrapper->stream_cast(STREAM_CAST_AS_STREAM) !== false) {
                return true;
            }
        } elseif (!in_array($type, ['MEMORY', 'TEMP', 'RFC2397', 'dir', 'glob'], true)) {
            return true;
        }
        $this->disk->complain("Cannot represent a stream of type {$type} as a File Descriptor");
        return false;
    }

    /** No resource is a process here. */
    private function refuseProcess(string $name): never
    {
        throw $this->error("{$name}(): supplied resource is not a valid process resource", 'TypeError');
    }

    /** @param resource $process */
    public function proc_close($process): int
    {
        $this->refuseProcess('proc_close');
    }

    /** @param resource $process */
    public function proc_terminate($process, int $signal = 15): bool
    {
        $this->refuseProcess('proc_terminate');
    }

    /** @param resource $process @return array<string, mixed> */
    public function proc_get_status($process): array
    {
        $this->refuseProcess('proc_get_status');
    }
}
