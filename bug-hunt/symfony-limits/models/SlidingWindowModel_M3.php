<?php

declare(strict_types=1);

namespace Hunt;

use TlaPhp\Php\Attribute\Constraint;
use TlaPhp\Php\Attribute\Invariant;

/**
 * Reduction of SlidingWindowLimiter::reserveTokens() + SlidingWindow + InMemoryStorage to integer time.
 * Files: Policy/SlidingWindowLimiter.php (SL:), Policy/SlidingWindow.php (SW:), Storage/InMemoryStorage.php (ST:).
 *
 * Time unit: 1 tick = 1/S second (S = 2); interval I ticks (2 s); limit M.
 * Reductions: floats -> exact ticks (I is a multiple of lcm(1..M) so the divisions by hit counts are exact);
 * every microtime() read inside one call is the same tick; createFromTimestamp -> whole seconds;
 * no lock (calls one at a time).
 */
final class SlidingWindowModelM3
{
    private const S = 2;
    private const I = 6;
    private const M = 3;
    private const HORIZON = 14;

    private int $now = 0;

    private bool $has = false;
    private int $h = 0;          // SW:24 $hitCount
    private int $lw = 0;         // SW:25 $hitCountForLastWindow
    private int $e = 0;          // SW:26 $windowEndAt
    private int $expireAt = 0;

    private int $violation = 0;
    private bool $edge = false;
    private bool $negativeReservation = false;

    public function tick(): void
    {
        $this->now += 1;
    }

    /** @param int<0, 3> $tokens */
    public function consume(int $tokens): void
    {
        $this->reserveTokens($tokens, 0, true);              // SL:138
    }

    /**
     * @param int<0, 3>   $tokens
     * @param -1|0|2|4|8  $maxTime  ticks, -1 = null
     */
    public function reserve(int $tokens, int $maxTime): void
    {
        $this->reserveTokens($tokens, $maxTime, false);      // SL:62
    }

    // SW:97-103 getHitCount() at tick $t
    private static function hitCountAt(int $h, int $lw, int $e, int $t): int
    {
        $p = min($t - ($e - self::I), self::I);
        return $h + intdiv($lw * (self::I - $p), self::I);
    }

    // SW:105-123 getFullCapacityTime() in ticks
    private static function fullCapacityTime(int $h, int $lw, int $e, int $now): int
    {
        if ($h > 0) {
            $windows = intdiv($h - 1, self::M);
            $hh = $h - $windows * self::M;
            return $e + self::I * ($windows + 1) - intdiv(self::I, $hh);
        }
        if ($lw > 0) {
            return $e - intdiv(self::I, $lw);
        }
        return $now;
    }

    // SW:125-151 calculateTimeForTokens($maxSize = M, $tokens) in ticks
    private static function calcTicks(int $h, int $lw, int $e, int $tokens, int $now): int
    {
        $remaining = self::M - self::hitCountAt($h, $lw, $e, $now);
        if ($remaining >= $tokens) {
            return 0;
        }
        $p = min($now - ($e - self::I), self::I);
        if ($h + $tokens <= self::M) {                                   // SW:140 $toRelease < $releasableInWindow
            return intdiv($lw * (self::I - $p) + self::I * ($h - self::M + $tokens - 1), $lw);   // SW:141
        }
        $inWindow = intdiv($h + $tokens + self::M - 1, self::M) - 1;     // SW:145
        $prev = min(self::M, $h - ($inWindow - 1) * self::M);            // SW:146
        $win = max(0, $h - $inWindow * self::M);                         // SW:147
        $toRel = $prev + $win - (self::M - $tokens + 1);                 // SW:148
        return ($e - $now) + ($inWindow - 1) * self::I + intdiv($toRel * self::I, max(1, $prev));   // SW:150
    }

    // SL:148-156 resetAt() in whole seconds
    private static function resetSeconds(int $h, int $lw, int $e, int $now): int
    {
        if (self::hitCountAt($h, $lw, $e, $now) === 0) {                 // SL:150 !$window->getHitCount()
            return intdiv($now, self::S);
        }
        $x = max($now, self::fullCapacityTime($h, $lw, $e, $now));
        return intdiv($x, self::S) + 1;                                  // SL:155 (int) max(...) + 1
    }

    private static function ceilSec(int $ticks): int
    {
        return intdiv($ticks + self::S - 1, self::S);
    }

    /**
     * the window that the limiter would work on at tick $t (ST:35 fetch, SL:77-87), as [h, lw, e]
     *
     * @return list<int>
     */
    private function effective(bool $has, int $h, int $lw, int $e, int $expireAt, int $t): array
    {
        if (!$has || $expireAt <= $t) {
            return [0, 0, $t + self::I];                                  // SL:79 new SlidingWindow
        }
        if ($t > $e) {                                                    // SW:84-87 isExpired()
            // SW:39-56 createFromPreviousWindow()
            $windows = max(1, 1 + intdiv($t - $e, self::I));
            $last = min(self::M, max(0, $h - ($windows - 1) * self::M));
            if ($windows === 1 || $last > 0) {
                return [max(0, $h - $windows * self::M), $last, $e + $windows * self::I];
            }
            return [0, 0, $t + self::I];
        }
        return [$h, $lw, $e];
    }

    // pure oracle: consume($k) at tick $t accepted from this stored state?
    private function acceptsAt(bool $has, int $h, int $lw, int $e, int $expireAt, int $k, int $t): bool
    {
        $w = $this->effective($has, $h, $lw, $e, $expireAt, $t);
        return self::M - self::hitCountAt($w[0], $w[1], $w[2], $t) >= $k;
    }

    private function checkReset(bool $has, int $h, int $lw, int $e, int $expireAt, int $resetSec, int $at): void
    {
        $t = max($resetSec * self::S, $at);
        if (!$this->acceptsAt($has, $h, $lw, $e, $expireAt, self::M, $t + 1)) {
            $this->violation = 12;                    // not full at resetAt
        } elseif ($t - self::S >= $at && $this->acceptsAt($has, $h, $lw, $e, $expireAt, self::M, $t - self::S)) {
            $this->violation = 13;                    // full a whole second before resetAt
        } elseif (!$this->acceptsAt($has, $h, $lw, $e, $expireAt, self::M, $t)) {
            $this->edge = true;
        }
    }

    private function reserveTokens(int $tokens, int $maxTime, bool $consume): void
    {
        // SL:70 $tokens > $this->limit: excluded by the argument range

        $w = $this->effective($this->has, $this->h, $this->lw, $this->e, $this->expireAt, $this->now);
        $h = $w[0];
        $lw = $w[1];
        $e = $w[2];
        $preHas = $this->has;
        $preH = $this->h;
        $preLw = $this->lw;
        $preE = $this->e;
        $preExp = $this->expireAt;

        $hitCount = self::hitCountAt($h, $lw, $e, $this->now);              // SL:90
        $available = self::M - $hitCount;                                   // SL:91

        if ($tokens === 0) {                                                // SL:92
            $resetDuration = self::calcTicks($h, $lw, $e, 1, $this->now);   // SL:93 calculateTimeForTokens($limit, 1)
            $retry = $available > 0 ? intdiv($this->now, self::S) : self::ceilSec($this->now + $resetDuration);   // SL:94
            if ($available <= 0 && !$this->acceptsAt($preHas, $preH, $preLw, $preE, $preExp, 1, $retry * self::S + 1)) {
                $this->violation = 2;
            }
            $this->checkReset($preHas, $preH, $preLw, $preE, $preExp, self::resetSeconds($h, $lw, $e, $this->now), $this->now);   // SL:96
            return;                                                         // SL:96 returned, never saved
        }

        if ($available >= $tokens) {                                        // SL:98
            $h = max(0, $h + $tokens);                                      // SL:99 add
            $retryTicks = $this->now;
            if ($available === $tokens) {                                   // SL:102
                $retryTicks += self::calcTicks($h, $lw, $e, 1, $this->now); // SL:103 (post-add window)
            }
            $remaining = self::M - self::hitCountAt($h, $lw, $e, $this->now);   // SL:106
            $retry = $available === $tokens ? self::ceilSec($retryTicks) : intdiv($retryTicks, self::S);   // SL:106
            $resetSec = self::resetSeconds($h, $lw, $e, $this->now);         // SL:106
            if ($remaining < 0) {
                $this->violation = 1;
            }
            if ($available === $tokens) {
                // retryAfter: the instant when one token is available again (post state)
                $exp = $this->now + self::S * 100;
                if (!$this->acceptsAt(true, $h, $lw, $e, $exp, 1, $retry * self::S + 1)) {
                    $this->violation = 8;              // retryAfter of an exhausted accepted call too early
                } elseif ($retry * self::S - self::S >= $this->now && $this->acceptsAt(true, $h, $lw, $e, $exp, 1, $retry * self::S - self::S)) {
                    $this->violation = 9;              // a whole second late
                } elseif (!$this->acceptsAt(true, $h, $lw, $e, $exp, 1, $retry * self::S)) {
                    $this->edge = true;
                }
            }
        } else {
            $wait = self::calcTicks($h, $lw, $e, $tokens, $this->now);      // SL:108
            $retry = self::ceilSec($this->now + $wait);                     // SL:113/123 ceil($now + $waitDuration)
            $r = $retry * self::S;
            // contract of refusal / reservation, judged on the state before the call
            if (!$this->acceptsAt($preHas, $preH, $preLw, $preE, $preExp, $tokens, $r + 1)) {
                $this->violation = 2;                  // retryAfter is not enough
            } elseif ($r - self::S >= $this->now && $this->acceptsAt($preHas, $preH, $preLw, $preE, $preExp, $tokens, $r - self::S)) {
                $this->violation = 3;                  // a whole second late
            } elseif (!$this->acceptsAt($preHas, $preH, $preLw, $preE, $preExp, $tokens, $r)) {
                $this->edge = true;
            }

            if ($maxTime >= 0 && ($maxTime === 0 || $wait > $maxTime)) {    // SL:111
                $this->checkReset($preHas, $preH, $preLw, $preE, $preExp, self::resetSeconds($h, $lw, $e, $this->now), $this->now);   // SL:113
                return;                                                     // SL:113-118
            }
            $h = max(0, $h + $tokens);                                      // SL:121 add
            $remaining = self::M - self::hitCountAt($h, $lw, $e, $this->now);   // SL:123
            $resetSec = self::resetSeconds($h, $lw, $e, $this->now);
            $timeToAct = $this->now + $wait;                                // SL:123 Reservation($now + $waitDuration)
            if ($remaining < 0) {
                $this->negativeReservation = true;
            }
            if (!$this->acceptsAt($preHas, $preH, $preLw, $preE, $preExp, $tokens, $timeToAct + 1)) {
                $this->violation = 10;                 // Reservation::getTimeToAct() too early
            }
        }

        // SL:126-127 save; SW:77-82 getExpirationTime(); ST:55
        $this->has = true;
        $this->h = $h;
        $this->lw = $lw;
        $this->e = $e;
        $windows = max(1, intdiv($h + self::M - 1, self::M));
        $this->expireAt = $this->now + self::ceilSec($e + $windows * self::I - $this->now) * self::S;
        $this->checkReset(true, $h, $lw, $e, $this->expireAt, $resetSec, $this->now);
    }

    #[Constraint]
    public function withinHorizon(): bool
    {
        return $this->now <= self::HORIZON && $this->h <= 7;
    }

    #[Invariant] public function acceptedRemainingNotNegative(): bool { return $this->violation !== 1; }
    #[Invariant] public function refusalRetryAfterEnough(): bool { return $this->violation !== 2; }
    #[Invariant] public function refusalRetryAfterNotLate(): bool { return $this->violation !== 3; }
    #[Invariant] public function exhaustedAcceptedRetryAfterEnough(): bool { return $this->violation !== 8; }
    #[Invariant] public function exhaustedAcceptedRetryAfterNotLate(): bool { return $this->violation !== 9; }
    #[Invariant] public function timeToActHonoured(): bool { return $this->violation !== 10; }
    #[Invariant] public function resetAtIsFullCapacity(): bool { return $this->violation !== 12; }
    #[Invariant] public function resetAtNotLate(): bool { return $this->violation !== 13; }
}
