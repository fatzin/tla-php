<?php
namespace Scratch;

use Symfony\Component\RateLimiter\Policy\SlidingWindow;
use TlaPhp\Php\Attribute\{Invariant, Range, Constraint};

/** SlidingWindow (final, @internal) held by a wrapper. The clock stands still, so getHitCount() is the hits of the current and the carried window. */
final class WindowCheck
{
    private SlidingWindow $w;
    private int $added = 0;
    private int $ops = 0;
    private int $hitsBeforeRaise = -1;
    private bool $raisedAndGrew = false;
    private bool $loweredAndGrew = false;
    private int $size = 0;

    public function __construct()
    {
        $this->w = new SlidingWindow('id', 10);
    }

    public function add(#[Range(1, 2)] int $hits): void
    {
        $this->ops++;
        $this->w->add($hits);
    }

    /** SlidingWindowLimiter::reserveTokens() calls configure($limit) before every use */
    public function configure(#[Range(1, 3)] int $maxSize): void
    {
        $this->ops++;
        $before = $this->w->getHitCount();
        $raise = $this->size !== 0 && $maxSize > $this->size;
        $lower = $this->size !== 0 && $maxSize < $this->size;
        $this->w->configure($maxSize);
        $this->size = $maxSize;
        $after = $this->w->getHitCount();
        if ($raise && $after > $before) {
            $this->raisedAndGrew = true;
        }
        if ($lower && $after > $before) {
            $this->loweredAndGrew = true;
        }
    }

    #[Constraint]
    public function small(): bool
    {
        return $this->ops <= 4;
    }

    // A bigger limit must not make a client wait longer: the hits it already made can only count less or the same.
    #[Invariant]
    public function raisingTheLimitNeverAddsHits(): bool
    {
        return !$this->raisedAndGrew;
    }

    #[Invariant]
    public function loweringTheLimitNeverAddsHits(): bool
    {
        return !$this->loweredAndGrew;
    }

    #[Invariant]
    public function hitsNeverNegative(): bool
    {
        return $this->w->getHitCount() >= 0;
    }

    // the time to wait for one token is never negative, and zero when it is available now
    #[Invariant]
    public function waitingTimeIsSane(): bool
    {
        if ($this->size === 0) {
            return true;
        }
        $t = $this->w->calculateTimeForTokens($this->size, 1);
        return $t >= 0 && (($this->size - $this->w->getHitCount() >= 1) === ($t == 0));
    }
}
