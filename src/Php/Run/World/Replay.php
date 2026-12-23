<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

use TlaPhp\Php\Run\Bridge;
use TlaPhp\Php\Run\Interpreter;
use TlaPhp\Php\Run\Thrown;

/**
 * Answers a process's operations from a log, and stops it at the first one the
 * log has no answer for. A process is a function of the answers it got, so the
 * log is all there is to its state.
 */
final class Replay implements Bridge
{
    private int $at = 0;
    /** @var list<Suspended> the readings of the clock after the end of the log, which were answered at once */
    public array $readings = [];

    /**
     * @param list<list<mixed>> $log those of the clock have 'now' as their third part
     * @param int|null $now what the clock says after the end of the log, up to the next operation
     */
    public function __construct(private readonly array $log, private ?int $now = null, private readonly bool $canPause = false, private readonly string $dialect = 'mysql')
    {
    }

    /** Whether the process asked for more than the time. */
    public bool $isAsked = false;
    /** @var list<array{int, Suspended}> what time it was each time the process asked, before it asked for anything else */
    public array $times = [];

    /**
     * Goes on after the start of the application, which another process did.
     *
     * @param list<array{int, Suspended}> $times what that one was told of the time
     * @return bool false when this one would be told something else
     */
    public function skip(array $times): bool
    {
        [$at, $readings] = [$this->at, $this->readings];
        foreach ($times as [$now, $reading]) {
            if (isset($this->log[$at]) ? ($this->log[$at][2] ?? null) !== 'now' || $this->log[$at][1] !== $now : $this->now !== $now) {
                return false;
            }
            isset($this->log[$at]) ? $at++ : $readings[] = $reading;
        }
        [$this->at, $this->readings] = [$at, $readings];
        return true;
    }

    public function call(string $operation, array $arguments, Interpreter $interpreter): mixed
    {
        if ($operation === 'dialect') {
            return $this->dialect;
        }
        if ($this->isAsked || $operation !== 'now') {
            $this->isAsked = true;
            if ($operation === 'rows' || $operation === 'recorded') {
                $interpreter->notes['Model::' . $operation . '() in a process is no step, so the others never come right before it: call Model::step() first if they can'] = true;
            }
            return $this->find($operation, $arguments, $interpreter);
        }
        $now = $this->find($operation, $arguments, $interpreter);
        $this->times[] = [$now, new Suspended($operation, $arguments, ...$interpreter->origin())];
        return $now;
    }

    /** The operation whose answer a paused process waits for. */
    public ?Suspended $wait = null;
    /** @var list<mixed> */
    private array $answer = [];

    /**
     * Has the answer ready for the process, which goes on when its fiber does.
     *
     * @param list<mixed> $answer
     */
    public function answer(array $answer, int $now): void
    {
        [$this->answer, $this->now, $this->wait, $this->readings] = [$answer, $now, null, []];
    }

    /** @param list<mixed> $arguments */
    private function find(string $operation, array $arguments, Interpreter $interpreter): mixed
    {
        if ($this->wait !== null) {
            // It has stopped here, and what still runs on the way out, such as a destructor, comes after that.
            throw $this->wait;
        }
        if ($operation === 'now' && !isset($this->log[$this->at]) && $this->now !== null) {
            $this->readings[] = new Suspended($operation, $arguments, ...$interpreter->origin());
            return $this->now;
        }
        if ($operation !== 'now') {
            // What a cache of the system has by now needs no clock, as it did when the log was made.
            while (isset($this->log[$this->at][2]) && $this->log[$this->at][2] === 'now') {
                $this->at++;
            }
        }
        if ($operation === 'now' && isset($this->log[$this->at]) && ($this->log[$this->at][2] ?? null) !== 'now') {
            return $this->guessNow($interpreter);
        }
        if (!isset($this->log[$this->at])) {
            $this->wait = new Suspended($operation, $arguments, ...$interpreter->origin());
            if (!$this->canPause) {
                throw $this->wait;
            }
            $interpreter->isPaused = true;
            \Fiber::suspend();
            $interpreter->isPaused = false;
            return self::give($this->answer, $interpreter);
        }
        return self::give($this->log[$this->at++], $interpreter);
    }

    /**
     * The clock is read where it was not when the log was made: what was looked for in a cache of the system is there by now, and is asked whether it is too old.
     * No answer of the log says what time it was, but that is known when it always was the same.
     */
    private function guessNow(Interpreter $interpreter): int
    {
        $times = array_column(array_filter($this->log, static fn (array $one) => ($one[2] ?? null) === 'now'), 1);
        if ($this->now !== null) {
            $times[] = $this->now;
        }
        $times = array_values(array_unique($times));
        return count($times) === 1 ? $times[0] : throw $interpreter->unsupported('A cache of the system asks for the time here, and it is not known any more what it was. Run it once more: what is in the cache is kept');
    }

    /** @param list<mixed> $answer */
    public static function give(array $answer, Interpreter $interpreter): mixed
    {
        if ($answer[0] === 'ok') {
            return $answer[1];
        }
        $error = $interpreter->instantiate($interpreter->need('TlaPhp\\Php\\DatabaseError'), [$answer[2]]);
        $error->props['kind'] = $answer[1];
        $error->props['sqlState'] = $answer[3];
        if (preg_match('/^SQLSTATE\[\w+\]:[^:]*: (\d+) (.*)$/s', $answer[2], $match) === 1) {
            [$error->props['errno'], $error->props['text']] = [(int) $match[1], $match[2]];
        }
        throw new Thrown($error);
    }
}
