<?php

declare(strict_types=1);

namespace Hunt;

use TlaPhp\Php\Attribute\Constraint;
use TlaPhp\Php\Attribute\Invariant;

/**
 * Reduction of FixedWindowLimiter::reserveTokens() (non-anchored path) + Window + InMemoryStorage
 * to integer time.  Files: Policy/FixedWindowLimiter.php (F:), Policy/Window.php (W:),
 * Storage/InMemoryStorage.php (ST:).
 *
 * Time unit: 1 tick = 1/S second, S = 2; interval = I ticks (2 s); limit L.
 * Reductions: floats -> exact ticks; createFromTimestamp -> whole seconds; no lock (calls one at a time);
 * `anchorAt` null; configure() is a no-op (limit and interval never change).
 * Violations are recorded in $violation and each contract is one #[Invariant].
 */
final class FixedWindowModel
{
    private const S = 2;
    private const I = 4;       // interval in ticks
    private const L = 2;       // limit
    private const HORIZON = 12;

    private int $now = 0;

    private bool $has = false;
    private int $hit = 0;
    private int $timer = 0;
    private int $expireAt = 0;

    private int $born = 0;      // ghost: timer of the first window of the live entry
    private int $granted = 0;   // ghost: tokens consumed/reserved on the live entry
    private int $violation = 0;
    private bool $negativeReservation = false;
    private bool $edge = false; // ghost: a retryAfter / timeToAct that is only good strictly after the announced second

    public function tick(): void
    {
        $this->now += 1;
    }

    /** @param int<0, 2> $tokens */
    public function consume(int $tokens): void
    {
        $this->reserveTokens($tokens, 0, true);          // F:154
    }

    /**
     * @param int<0, 2>   $tokens
     * @param -1|0|2|4|8  $maxTime  ticks, -1 = null
     */
    public function reserve(int $tokens, int $maxTime): void
    {
        $this->reserveTokens($tokens, $maxTime, false);  // F:72
    }

    // W:92-102 getCarriedHitCount()
    private static function carried(int $hit, int $timer, int $now): int
    {
        $elapsed = $now - $timer;
        if ($elapsed <= self::I) {
            return $hit;
        }
        return max(0, $hit - intdiv($elapsed, self::I) * self::L);
    }

    // W:115-124 calculateAvailabilityTime() (ticks)
    private static function availTime(int $hit, int $timer, int $tokens, int $now): int
    {
        if (self::L - $hit >= $tokens) {
            return $now;
        }
        $inWindow = intdiv($hit + $tokens + self::L - 1, self::L) - 1;
        return $timer + self::I * $inWindow;
    }

    // W:104-107 calculateTimeForTokens(): (int) ceil(avail - now) in SECONDS
    private static function calcSeconds(int $hit, int $timer, int $tokens, int $now): int
    {
        $d = self::availTime($hit, $timer, $tokens, $now) - $now;
        if ($d >= 0) {
            return intdiv($d + self::S - 1, self::S);
        }
        return -intdiv(-$d, self::S);
    }

    // pure oracle: would consume($k) at tick $t be accepted with this stored state (nothing else happens)?
    private static function acceptsAt(bool $has, int $hit, int $timer, int $expireAt, int $k, int $t): bool
    {
        if (!$has || $expireAt <= $t) {
            return self::L >= $k;
        }
        return self::L - self::carried($hit, $timer, $t) >= $k;
    }

    // F:162-170 resetAt($window, $now, $availableTokens) in whole seconds
    private static function resetSeconds(int $hit, int $timer, int $avail, int $now): int
    {
        if ($avail >= self::L) {
            return intdiv($now, self::S);
        }
        return intdiv(self::availTime($hit, $timer, self::L, $now) + self::S - 1, self::S);   // F:169 ceil(...)
    }

    // RateLimit::getResetAt() contract: "when the limiter is back to its full capacity"
    private function checkReset(bool $has, int $hit, int $timer, int $expireAt, int $resetSec, int $at): void
    {
        $t = max($resetSec * self::S, $at);
        if (!self::acceptsAt($has, $hit, $timer, $expireAt, self::L, $t + 1)) {
            $this->violation = 12;                       // not at full capacity at resetAt
        } elseif ($t - self::S >= $at && self::acceptsAt($has, $hit, $timer, $expireAt, self::L, $t - self::S)) {
            $this->violation = 13;                       // full capacity a whole second before resetAt
        } elseif (!self::acceptsAt($has, $hit, $timer, $expireAt, self::L, $t)) {
            $this->edge = true;
        }
    }

    private function reserveTokens(int $tokens, int $maxTime, bool $consume): void
    {
        // F:80  $tokens > $this->limit throws: excluded by the argument range

        // ST:35 fetch(): expired entry dropped; F:97-101 new Window(...$now) or the stored one
        $live = $this->has && $this->expireAt > $this->now;
        if ($live) {
            $hit = $this->hit;
            $timer = $this->timer;
            $born = $this->born;
            $granted = $this->granted;
        } else {
            $hit = 0;
            $timer = $this->now;
            $born = $this->now;
            $granted = 0;
        }
        $preHas = $live;
        $preHit = $hit;
        $preTimer = $timer;
        $preExpire = $this->expireAt;

        $available = self::L - self::carried($hit, $timer, $this->now);      // F:103 -> W:81
        $second = intdiv($this->now, self::S) * self::S;                       // F:105 floor($now)

        if ($tokens === 0) {                                                   // F:108
            // peek: RateLimit accepted = true.  Nothing is saved (F:142).
            $this->checkReset($preHas, $preHit, $preTimer, $preExpire, self::resetSeconds($hit, $timer, $available, $this->now), $this->now);   // F:110
            return;
        } elseif ($available >= $tokens) {                                     // F:111
            // W:64-74 add($tokens, $now)
            if ($this->now - $timer > self::I) {
                $hit = self::carried($hit, $timer, $this->now);
                $timer = $this->now;
            }
            $hit = max(0, $hit + $tokens);
            $retry = intdiv($second, self::S);                                 // F:114 (seconds)
            if ($available === $tokens) {                                      // F:115
                $retry += self::calcSeconds($hit, $timer, 1, $second);         // F:116
            }
            $remaining = self::L - self::carried($hit, $timer, $this->now);    // F:119
            $resetSec = self::resetSeconds($hit, $timer, $remaining, $this->now);   // F:120
            $granted += $tokens;
            $timeToAct = $this->now;
            if ($remaining < 0) {
                $this->violation = 1;                // accepted call reports negative remaining
            }
            if ($available === $tokens) {
                // retry = when one more token is available again, post state
                $r = $retry * self::S;
                if (!self::acceptsAt(true, $hit, $timer, $this->now + self::I * 8, 1, $r + 1)) {
                    $this->violation = 8;            // retryAfter of an accepted-but-exhausted call too early
                } elseif ($r - self::S >= $this->now && self::acceptsAt(true, $hit, $timer, $this->now + self::I * 8, 1, $r - self::S)) {
                    $this->violation = 9;            // retryAfter later than needed
                } elseif (!self::acceptsAt(true, $hit, $timer, $this->now + self::I * 8, 1, $r)) {
                    $this->edge = true;              // only accepted strictly after retryAfter (closed window end)
                }
            }
        } else {
            // F:122-123
            $wait = $consume ? 0 : self::calcSeconds($hit, $timer, $tokens, $this->now);
            $retry = intdiv($second, self::S) + self::calcSeconds($hit, $timer, $tokens, $second);
            $r = $retry * self::S;
            $k = $tokens;
            // contract of the refusal / the reservation (oracle on the state before the call)
            if (!self::acceptsAt($preHas, $preHit, $preTimer, $preExpire, $k, $r + 1)) {
                $this->violation = 2;                // retryAfter is not enough
            } elseif ($r - self::S >= $this->now && self::acceptsAt($preHas, $preHit, $preTimer, $preExpire, $k, $r - self::S)) {
                $this->violation = 3;                // retryAfter a whole second late
            } elseif (!self::acceptsAt($preHas, $preHit, $preTimer, $preExpire, $k, $r)) {
                $this->edge = true;                  // only strictly after retryAfter (closed window end)
            }

            // F:126
            if ($maxTime >= 0 && ($maxTime === 0 || $wait * self::S > $maxTime)) {
                $this->checkReset($preHas, $preHit, $preTimer, $preExpire, self::resetSeconds($hit, $timer, $available, $this->now), $this->now);   // F:128
                return;                              // F:128-133 refused, nothing saved
            }

            // W:64-74 add($tokens, $now)
            if ($this->now - $timer > self::I) {
                $hit = self::carried($hit, $timer, $this->now);
                $timer = $this->now;
            }
            $hit = max(0, $hit + $tokens);
            $remaining = self::L - self::carried($hit, $timer, $this->now);   // F:138
            $resetSec = self::resetSeconds($hit, $timer, $remaining, $this->now);   // F:139
            $granted += $tokens;
            $timeToAct = $this->now + $wait * self::S;                          // F:149
            if ($remaining < 0) {
                $this->negativeReservation = true;   // reservation reports negative remaining (ghost, not an invariant)
            }
            if (!self::acceptsAt($preHas, $preHit, $preTimer, $preExpire, $k, $timeToAct + 1)) {
                $this->violation = 10;               // Reservation::getTimeToAct() too early
            }
        }

        // cumulative: tokens due by $timeToAct <= L per window started since $born
        if ($granted > self::L * (intdiv($timeToAct - $born, self::I) + 1)) {
            $this->violation = 11;
        }

        // F:142-143  save
        $this->has = true;
        $this->hit = $hit;
        $this->timer = $timer;
        $this->born = $born;
        $this->granted = $granted;
        // W:47 getExpirationTime() = I * max(1, ceil(hit / L)); ST:55
        $this->expireAt = $this->now + self::I * max(1, intdiv($hit + self::L - 1, self::L));
        $this->checkReset(true, $hit, $timer, $this->expireAt, $resetSec, $this->now);
    }

    #[Constraint]
    public function withinHorizon(): bool
    {
        return $this->now <= self::HORIZON && $this->granted <= 7;
    }

    #[Invariant] public function acceptedRemainingNotNegative(): bool { return $this->violation !== 1; }
    #[Invariant] public function refusalRetryAfterEnough(): bool { return $this->violation !== 2; }
    #[Invariant] public function refusalRetryAfterNotLate(): bool { return $this->violation !== 3; }
    #[Invariant] public function exhaustedAcceptedRetryAfterEnough(): bool { return $this->violation !== 8; }
    #[Invariant] public function exhaustedAcceptedRetryAfterNotLate(): bool { return $this->violation !== 9; }
    #[Invariant] public function resetAtIsFullCapacity(): bool { return $this->violation !== 12; }
    #[Invariant] public function resetAtNotLate(): bool { return $this->violation !== 13; }
    #[Invariant] public function timeToActHonoured(): bool { return $this->violation !== 10; }
    #[Invariant] public function neverMoreThanLPerWindow(): bool { return $this->violation !== 11; }
}
