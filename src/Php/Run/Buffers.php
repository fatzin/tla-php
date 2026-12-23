<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** The buffers of ob_start() for a program on the command line: what may be done with each, and what its callback is told. */
final class Buffers
{
    private const int STARTED = 0x1000;
    private const int DISABLED = 0x2000;
    private const int PROCESSED = 0x4000;

    private bool $isCalling = false;
    /** Whether the last callback returned, which only then has a result that cannot be text. */
    private bool $hasAnswered = false;

    /** Whether there was a buffer that is passed on as soon as it has a size. */
    public bool $hasSizes = false;
    private bool $isTelling = false;
    /** Whether PHP gave up all buffers, and makes no other. */
    private bool $isOff = false;
    /** What a callback threw, which goes on when its text is where it belongs. */
    private ?Thrown $thrown = null;

    public function __construct(private readonly Interpreter $interpreter)
    {
    }

    public function isBusy(): bool
    {
        return $this->isCalling;
    }

    /** A callback used a function that its own buffer needs: PHP drops all buffers and ends the program. */
    public function refuseUse(string $name): never
    {
        $interpreter = $this->interpreter;
        $interpreter->output = $interpreter->buffers[0][0];
        $interpreter->buffers = [];
        [$this->isCalling, $this->isOff] = [false, true];
        $interpreter->fail("{$name}(): Cannot use output buffering in output buffering display handlers", null, null, E_ERROR);
    }

    /** Passes the last buffer on when what was just written, in one piece, made it as long as it may be. */
    public function overflow(bool $isOnePiece = true): void
    {
        $interpreter = $this->interpreter;
        $level = count($interpreter->buffers) - 1;
        $size = $interpreter->buffers[$level][2]['size'] ?? 0;
        if ($size === 0 || $this->isCalling || $this->isTelling || strlen($interpreter->output) < $size || ($interpreter->buffers[$level][2]['flags'] & self::DISABLED) !== 0) {
            return;
        }
        if (!$isOnePiece) {
            throw $interpreter->unsupported('What a buffer with a size is given piece by piece is not modelled for this function');
        }
        $this->pass($level, $this->run($level, 0));
        $this->goOn();
    }

    /** Writes to what is below a buffer. */
    private function pass(int $level, string $text): void
    {
        $interpreter = $this->interpreter;
        if ($text === '' || !isset($interpreter->buffers[$level])) {
            return;
        }
        $interpreter->buffers[$level][0] .= $text;
        if ($level > 0 && ($interpreter->buffers[$level - 1][2]['size'] ?? 0) > 0) {
            $last = array_pop($interpreter->buffers);
            [$kept, $interpreter->output] = [$interpreter->output, $last[0]];
            $this->overflow();
            [$last[0], $interpreter->output] = [$interpreter->output, $kept];
            $interpreter->buffers[] = $last;
        }
    }

    private function goOn(): void
    {
        if ($this->thrown !== null) {
            [$thrown, $this->thrown] = [$this->thrown, null];
            throw $thrown;
        }
    }

    public function start(?Lambda $callback, string $name, int $size, int $flags): bool
    {
        if ($this->isCalling) {
            $this->refuseUse('ob_start');
        }
        if ($this->isOff) {
            $this->interpreter->warn('ob_start(): Failed to create buffer', E_NOTICE);
            return false;
        }
        $this->hasSizes = $this->hasSizes || $size > 0;
        $this->interpreter->buffers[] = [$this->interpreter->output, $callback, ['name' => $name, 'flags' => ($flags & PHP_OUTPUT_HANDLER_STDFLAGS) | ($callback === null ? 0 : 1), 'size' => max(0, $size)]];
        $this->interpreter->output = '';
        return true;
    }

    public function call(string $name): mixed
    {
        $interpreter = $this->interpreter;
        if ($interpreter->buffers === []) {
            if ($name !== 'ob_get_clean') {
                [$what, $or] = match ($name) {
                    'ob_flush' => ['flush', 'flush'],
                    'ob_clean', 'ob_end_clean' => ['delete', 'delete'],
                    default => ['delete and flush', 'delete or flush'],
                };
                $interpreter->warn("{$name}(): Failed to {$what} buffer. No buffer to {$or}", E_NOTICE);
            }
            return false;
        }
        $level = count($interpreter->buffers) - 1;
        ['name' => $handler, 'flags' => $flags] = $interpreter->buffers[$level][2];
        $refuse = static fn (string $what) => $interpreter->warn("{$name}(): Failed to {$what} buffer of {$handler} ({$level})", E_NOTICE);
        if ($name === 'ob_flush' || $name === 'ob_clean') {
            if (($flags & ($name === 'ob_flush' ? PHP_OUTPUT_HANDLER_FLUSHABLE : PHP_OUTPUT_HANDLER_CLEANABLE)) === 0) {
                $refuse($name === 'ob_flush' ? 'flush' : 'delete');
                return false;
            }
            $this->isCalling && $this->refuseUse($name);
            $text = $this->run($level, $name === 'ob_flush' ? PHP_OUTPUT_HANDLER_FLUSH : PHP_OUTPUT_HANDLER_CLEAN);
            $this->pass($level, $name === 'ob_flush' ? $text : '');
            $this->goOn();
            return true;
        }
        $isDropped = str_ends_with($name, 'clean');
        $result = str_starts_with($name, 'ob_get_') ? $this->read() : true;
        if (($flags & PHP_OUTPUT_HANDLER_REMOVABLE) === 0) {
            $refuse($isDropped ? 'discard' : 'send');
            if ($result === true) {
                return false;
            }
            $refuse('delete');
            return $result;
        }
        $this->isCalling && $this->refuseUse($name);
        $this->end($isDropped);
        return $result;
    }

    /** Ends the last buffer, whatever its flags say. */
    public function end(bool $isDropped = false): void
    {
        $interpreter = $this->interpreter;
        $level = count($interpreter->buffers) - 1;
        $text = $this->run($level, PHP_OUTPUT_HANDLER_FINAL | ($isDropped ? PHP_OUTPUT_HANDLER_CLEAN : 0));
        $this->pass($level, $isDropped ? '' : $text);
        $interpreter->output = $interpreter->buffers[$level][0];
        array_splice($interpreter->buffers, $level);
        $this->goOn();
    }

    public function read(): string|false
    {
        $last = $this->interpreter->buffers[array_key_last($this->interpreter->buffers) ?? -1] ?? null;
        return $last === null ? false : (($last[2]['flags'] & self::DISABLED) !== 0 ? '' : $this->interpreter->output);
    }

    /** Has the callback of the last buffer make what is shown of its text, and empties it. */
    private function run(int $level, int $flags): string
    {
        $interpreter = $this->interpreter;
        $text = $interpreter->output;
        [, $callback, $state] = $interpreter->buffers[$level];
        if (($state['flags'] & self::DISABLED) !== 0) {
            // What was written since then went past it.
            $interpreter->buffers[$level][0] .= $text;
            $interpreter->output = '';
            if (PHP_VERSION_ID >= 80400 || ($flags & PHP_OUTPUT_HANDLER_FINAL) !== 0) {
                return '';
            }
            $text = '';
        }
        $flags |= ($state['flags'] & self::STARTED) === 0 ? PHP_OUTPUT_HANDLER_START : 0;
        $interpreter->buffers[$level][2]['flags'] |= self::STARTED;
        if ($callback === null) {
            $interpreter->buffers[$level][2]['flags'] |= self::PROCESSED;
            $interpreter->output = '';
            return $text;
        }
        $interpreter->output = '';
        [$this->isCalling, $this->hasAnswered] = [true, false];
        try {
            $result = $interpreter->callValue($callback, [$text, $flags]);
            $this->hasAnswered = true;
        } catch (Thrown $thrown) {
            $this->thrown = $thrown;
            $interpreter->buffers[$level][2]['flags'] |= self::DISABLED;
        } finally {
            $this->isCalling = false;
            if (!$this->isOff) {
                $written = $interpreter->output;
                $interpreter->output = '';
            }
        }
        if (!$this->hasAnswered) {
            return $text;
        }
        if ($written !== '' && PHP_VERSION_ID >= 80500) {
            $who = $interpreter->running === [] ? ($flags & PHP_OUTPUT_HANDLER_FINAL) === 0 ? 'main(): ' : '' : $interpreter->running[array_key_last($interpreter->running)][1] . '(): ';
            $this->isTelling = true;
            try {
                $interpreter->warn("{$who}Producing output from user output handler {$state['name']} is deprecated", E_DEPRECATED);
            } catch (Thrown $thrown) {
                $this->thrown = $thrown;
            } finally {
                $this->isTelling = false;
            }
            $interpreter->buffers[$level][0] .= $interpreter->output;
            $interpreter->output = '';
        }
        if ($result === false) {
            $interpreter->buffers[$level][2]['flags'] |= self::DISABLED;
            return $text;
        }
        $interpreter->buffers[$level][2]['flags'] |= self::PROCESSED;
        try {
            return $result === true ? '' : $interpreter->toString($result);
        } catch (Thrown $thrown) {
            $this->thrown = $thrown;
            return '';
        }
    }

    /** @return array<string, int|string>|list<array<string, int|string>> what ob_get_status() gives */
    public function describe(bool $isWhole): array
    {
        $all = [];
        foreach ($this->interpreter->buffers as $level => [, $callback, $state]) {
            $isDisabled = ($state['flags'] & self::DISABLED) !== 0;
            $used = $isDisabled ? 0 : strlen($this->interpreter->buffers[$level + 1][0] ?? $this->interpreter->output);
            $all[] = ['name' => $state['name'], 'type' => $callback === null ? 0 : 1, 'flags' => $state['flags'], 'level' => $level, 'chunk_size' => $state['size'], 'buffer_size' => match (true) {
                $isDisabled => 0,
                $state['size'] > 0 => max(intdiv($state['size'] + 0xFFF, 0x1000), intdiv($used, 0x1000) + 1) * 0x1000,
                default => max(1, intdiv($used, 0x4000) + 1) * 0x4000,
            }, 'buffer_used' => $used];
        }
        return $isWhole ? $all : ($all === [] ? [] : $all[array_key_last($all)]);
    }
}
