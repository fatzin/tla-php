<?php

declare(strict_types=1);

namespace Hunt;

use TlaPhp\Php\Attribute\Constraint;
use TlaPhp\Php\Attribute\Invariant;

/**
 * Reduction of Symfony\Component\RateLimiter\Policy\TokenBucketLimiter::reserveTokens()
 * (+ TokenBucket, Rate, InMemoryStorage) to integer time.
 *
 * Time unit: one tick = 1/S second (S = 2).  microtime(true) -> $now (ticks).
 * Rate: refill A tokens every R ticks (2 s = 4 ticks), burst B.
 * Line references are to src/Symfony/Component/RateLimiter/Policy/TokenBucketLimiter.php (L:),
 * TokenBucket.php (TB:), Rate.php (RA:) and Storage/InMemoryStorage.php (ST:).
 *
 * Reduction: floats -> ticks (exact), DateTimeImmutable::createFromTimestamp(x) -> whole seconds,
 * lock omitted (calls run one at a time), exceptions -> flag only.
 * $violation records the first broken contract; each #[Invariant] states one contract.
 */
final class TokenBucketModelA2B3R3
{
    private const S = 2;       // ticks per second
    private const R = 3;       // refillTime in ticks
    private const A = 2;       // refillAmount
    private const B = 3;       // maxBurst
    private const HORIZON = 10;

    private int $now = 0;

    // InMemoryStorage entry
    private bool $has = false;
    private int $tokens = 0;
    private int $timer = 0;
    private int $expireAt = 0;

    // ghosts
    private int $born = 0;        // tick the live bucket was created
    private int $granted = 0;     // tokens consumed or reserved on the live bucket
    private int $violation = 0;

    public function tick(): void
    {
        $this->now += 1;
    }

    /** @param int<0, 3> $tokens */
    public function consume(int $tokens): void
    {
        $this->reserveTokens($tokens, 0, true);          // L:131
    }

    /**
     * @param int<0, 3>  $tokens
     * @param -1|0|2|4|7   $maxTime  ticks; -1 stands for null
     */
    public function reserve(int $tokens, int $maxTime): void
    {
        $this->reserveTokens($tokens, $maxTime, false);  // L:56
    }

    private function reserveTokens(int $tokens, int $maxTime, bool $consume): void
    {
        // L:64  $tokens > $this->maxBurst throws -> argument range keeps tokens <= B

        // ST:35  fetch(): an expired entry is dropped
        $live = $this->has && $this->expireAt > $this->now;
        if ($live) {                                     // L:71-74
            $btokens = $this->tokens;
            $btimer = $this->timer;
            $born = $this->born;
            $granted = $this->granted;
        } else {
            $btokens = self::B;
            $btimer = $this->now;
            $born = $this->now;
            $granted = 0;
        }

        // L:79 -> TB:75-85 getAvailableTokens() (it also moves the timer)
        $elapsed = max(0, $this->now - $btimer);
        $cycles = intdiv($elapsed, self::R);
        $newTokens = $cycles * self::A;                  // RA:108-113
        if ($newTokens > 0) {
            $btimer += $cycles * self::R;                // RA:120-125
        }
        $available = min(self::B, $btokens + $newTokens);   // TB:84
        if ($available > self::B) {                      // L:81
            $available = self::B;
        }

        if ($available >= $tokens) {                     // L:85
            $btokens = $available - $tokens;             // L:87
            $resetSec = self::resetSeconds($available - $tokens, $this->now, $btimer);   // L:95
            $granted += $tokens;
            $timeToAct = $this->now;
            if ($granted > self::B + self::A * intdiv($timeToAct - $born, self::R)) {
                $this->violation = 5;                    // more tokens than the bucket ever produced
            }
            if ($btokens < 0 || $btokens > self::B) {
                $this->violation = 1;                    // remaining tokens out of range for an accepted call
            }
        } else {
            // L:98
            $need = max(1, $tokens) - $available;
            // L:99, RA:88-93
            $cyc = intdiv($need + self::A - 1, self::A);
            $wait = $btimer + self::R * $cyc - $this->now;
            $retryTick = $btimer + self::R * $cyc;                          // instant of the refill
            $retry = intdiv($retryTick + self::S - 1, self::S) * self::S;   // L:103/116 ceil($now + $waitDuration)
            $k = max(1, $tokens);

            // contract of a refusal / reservation: the tokens are really there at the announced time,
            // and the announced time is not a whole second later than needed.  Oracle uses the stored state.
            if (!$this->acceptsAt($k, $retry)) {
                $this->violation = 2;                    // waiting until retryAfter is not enough
            } elseif ($retry - self::S >= $this->now && $this->acceptsAt($k, $retry - self::S)) {
                $this->violation = 3;                    // retryAfter later than necessary
            }
            if ($wait <= 0) {
                $this->violation = 4;                    // a refusal that asks to wait 0 or less
            }

            if ($maxTime >= 0 && $wait > $maxTime) {     // L:101
                $this->checkReset(self::resetSeconds($available, $this->now, $btimer), $this->now);   // L:103
                return;                                  // L:103-107 nothing saved
            }
            $btokens = $available - $tokens;             // L:114
            $resetSec = self::resetSeconds($available - $tokens, $this->now, $btimer);   // L:116
            $granted += $tokens;
            $timeToAct = $this->now + $wait;             // L:116
            if ($granted > self::B + self::A * intdiv($timeToAct - $born, self::R)) {
                $this->violation = 5;
            }
        }

        if ($tokens !== 0) {                             // L:119
            $this->has = true;
            $this->tokens = $btokens;
            $this->timer = $btimer;
            $this->born = $born;
            $this->granted = $granted;
            // ST:55  expiry = now + TB:94  calculateTimeForTokens(max(burst, burst - tokens))
            $e = max(self::B, self::B - $btokens);
            $this->expireAt = $this->now + intdiv($e + self::A - 1, self::A) * self::R;
        }
        $this->checkReset($resetSec, $this->now);
    }

    // L:136-144 resetAt($availableTokens, $now, $timer) in whole seconds
    private static function resetSeconds(int $avail, int $now, int $timer): int
    {
        if ($avail >= self::B) {
            return intdiv($now, self::S);
        }
        $cyc = intdiv(self::B - $avail + self::A - 1, self::A);
        return intdiv($timer + self::R * $cyc + self::S - 1, self::S);
    }

    // RateLimit::getResetAt() contract: "when the limiter is back to its full capacity" (RateLimit.php:43-46)
    private function checkReset(int $resetSec, int $at): void
    {
        $t = max($resetSec * self::S, $at);              // (int)$now rounds down: "already full" is judged at $now
        if (!$this->acceptsAt(self::B, $t)) {
            $this->violation = 6;                        // not full at resetAt
        } elseif ($t - self::S >= $at && $this->acceptsAt(self::B, $t - self::S)) {
            $this->violation = 7;                        // already full a whole second before resetAt
        }
    }

    // would consume($k) at tick $t be accepted, from the stored state, when nothing else happens? (pure)
    private function acceptsAt(int $k, int $t): bool
    {
        if (!$this->has || $this->expireAt <= $t) {
            return self::B >= $k;
        }
        $elapsed = max(0, $t - $this->timer);
        $avail = min(self::B, $this->tokens + intdiv($elapsed, self::R) * self::A);
        return $avail >= $k;
    }

    #[Constraint]
    public function withinHorizon(): bool
    {
        return $this->now <= self::HORIZON && $this->granted <= 7;
    }

    #[Invariant]
    public function acceptedRemainingInRange(): bool
    {
        return $this->violation !== 1;
    }

    #[Invariant]
    public function retryAfterIsEnough(): bool
    {
        return $this->violation !== 2;
    }

    #[Invariant]
    public function retryAfterIsNotLate(): bool
    {
        return $this->violation !== 3;
    }

    #[Invariant]
    public function refusalWaitsPositive(): bool
    {
        return $this->violation !== 4;
    }

    #[Invariant]
    public function neverMoreThanProduced(): bool
    {
        return $this->violation !== 5;
    }

    #[Invariant]
    public function resetAtIsFullCapacity(): bool
    {
        return $this->violation !== 6;
    }

    #[Invariant]
    public function resetAtIsNotLate(): bool
    {
        return $this->violation !== 7;
    }

    #[Invariant]
    public function bucketBounded(): bool
    {
        return !$this->has || $this->tokens <= self::B;
    }
}
