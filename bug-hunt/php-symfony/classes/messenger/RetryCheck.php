<?php
namespace Scratch;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use TlaPhp\Php\Attribute\{Invariant, Range, Values};

final class Msg
{
}

/** The real MultiplierRetryStrategy asked about envelopes that were redelivered 0..4 times. */
final class RetryCheck
{
    private MultiplierRetryStrategy $s;
    private int $lastRetries = -1;
    private int $lastWait = 0;
    private bool $lastRetryable = false;
    private array $waits = [];

    public function __construct(
        #[Range(0, 2)] private int $maxRetries,
        #[Values(0, 2, 4)] private int $delay,
        #[Values(1.0, 2.0)] private float $multiplier,
        #[Values(0, 3, 40)] private int $maxDelay,
        #[Values(0.0, 0.25)] private float $jitter,
    ) {
        $this->s = new MultiplierRetryStrategy($maxRetries, $delay, $multiplier, $maxDelay, $jitter);
    }

    public function ask(#[Range(0, 2)] int $retries): void
    {
        $envelope = new Envelope(new Msg(), $retries === 0 ? [] : [new RedeliveryStamp($retries, new \DateTimeImmutable('now'))]);
        $this->lastRetries = $retries;
        $this->lastWait = $this->s->getWaitingTime($envelope);
        $this->lastRetryable = $this->s->isRetryable($envelope);
        $this->waits[$retries] = $this->lastWait;
    }

    #[Invariant]
    public function neverWaitsForNegativeTime(): bool
    {
        return $this->lastWait >= 0;
    }

    #[Invariant]
    public function maximumDelayIsHonoured(): bool
    {
        return $this->maxDelay === 0 || $this->lastWait <= $this->maxDelay;
    }

    #[Invariant]
    public function retryableUntilMaxRetries(): bool
    {
        return $this->lastRetries < 0 || $this->lastRetryable === ($this->lastRetries < $this->maxRetries);
    }

    #[Invariant]
    public function noJitterMeansExponentialDelay(): bool
    {
        if ($this->jitter > 0.0 || $this->lastRetries < 0) {
            return true;
        }
        $exact = (int) ceil($this->delay * $this->multiplier ** $this->lastRetries);
        return $this->lastWait === ($this->maxDelay > 0 ? min($exact, $this->maxDelay) : $exact);
    }

    #[Invariant]
    public function jitterStaysWithinItsBounds(): bool
    {
        if ($this->jitter === 0.0 || $this->lastRetries < 0 || $this->maxDelay > 0) {
            return true;
        }
        $d = $this->delay * $this->multiplier ** $this->lastRetries;
        return $this->lastWait >= floor($d - $d * $this->jitter) - 1 && $this->lastWait <= ceil($d + $d * $this->jitter) + 1;
    }
}
