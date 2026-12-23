<?php

declare(strict_types=1);

namespace Hunt;

use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Range;

/**
 * Reduction of Symfony\Component\RateLimiter\CompoundLimiter::consume() (CompoundLimiter.php:37-62, "CL:").
 *
 * Each sub-limiter is a window that has already started (time is frozen): a counter with a limit,
 * limiter i accepts consume($n) iff used_i + $n <= limit_i and then records the hits (FixedWindowLimiter.php:111-112).
 * Two limiters, in the order they are given to the CompoundLimiter.  The loop, the `break` at the first
 * refusal (CL:47-50) and the result are those of the original.
 *
 * Property taken from the task description: "CompoundLimiter does not consume from one limiter when another refuses".
 * The code documents the opposite: Tests/CompoundLimiterTest.php:60 "Limiter 1 was consumed before limiter 2
 * rejected the request"; CHANGELOG 8.2 "Make CompoundLimiter::consume() stop at the first limiter that rejects".
 */
final class CompoundLimiterModel
{
    private const LIMIT1 = 3;
    private const LIMIT2 = 1;

    private int $used1 = 0;
    private int $used2 = 0;
    private int $violation = 0;
    private int $lastRemaining = 0;
    private bool $lastAccepted = true;

    /** @param int<0, 2> $tokens */
    public function consume(int $tokens): void
    {
        $before1 = $this->used1;
        $before2 = $this->used2;

        $accepted = true;
        $remaining = 0;
        $first = true;

        // foreach ($this->limiters as $limiter)  CL:41
        for ($i = 1; $i <= 2; $i++) {
            if ($i === 1) {
                $limit = self::LIMIT1;
                $used = $this->used1;
            } else {
                $limit = self::LIMIT2;
                $used = $this->used2;
            }
            // $rateLimit = $limiter->consume($tokens)  CL:42  (FixedWindowLimiter.php:111-120 for $tokens > 0)
            $ok = $used + $tokens <= $limit;
            if ($ok) {
                $used += $tokens;
            }
            $rem = $limit - $used;
            if ($i === 1) {
                $this->used1 = $used;
            } else {
                $this->used2 = $used;
            }

            if (!$ok) {                                  // CL:47
                $accepted = false;
                $remaining = $rem;                       // CL:48 $minimalRateLimit = $rateLimit
                break;                                   // CL:49
            }
            if ($first || $rem < $remaining) {           // CL:52 isMoreRestrictive(): fewer remaining tokens
                $remaining = $rem;
                $first = false;
            }
        }

        $this->lastAccepted = $accepted;
        $this->lastRemaining = $remaining;
        if (!$accepted && ($this->used1 !== $before1 || $this->used2 !== $before2)) {
            $this->violation = 1;                        // a refused request still consumed tokens
        }
    }

    #[Invariant]
    public function refusedRequestConsumesNothing(): bool
    {
        return $this->violation !== 1;
    }

    #[Invariant]
    public function remainingNeverNegative(): bool
    {
        return $this->lastRemaining >= 0;
    }
}
