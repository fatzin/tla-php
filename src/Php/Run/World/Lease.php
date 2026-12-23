<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/**
 * How long a worker may keep a job before its queue gives it to another one: the ttr of Yii, the retry_after of
 * Laravel and the redeliver_timeout of Messenger. The worker that had it is not stopped.
 *
 * A job that a worker has is its entry in the queue, with
 *  - `since`: when it was taken, or null once the queue does not wait for this worker any more;
 *  - `isLost`: whether the queue gave it to another one, or forgot it;
 *  - `isAsleep`: whether the worker is in a sleep() whose time has passed.
 */
final class Lease
{
    /**
     * - `seconds`: null when the queue waits for as long as it takes;
     * - `name`: what the framework calls it;
     * - `counts`: whether a job that is given again is another attempt;
     * - `keeps`: whether a job that failed stays where it is until its time is over;
     * - `isOwn`: whether each worker confirms only what it got itself, and not the job;
     * - `timeout`: after how many seconds the worker stops itself.
     */
    public const array NONE = ['seconds' => null, 'name' => '', 'counts' => true, 'keeps' => false, 'isOwn' => false, 'timeout' => null];

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    public static function begin(array $entry, int $now): array
    {
        return ['since' => $now, 'isLost' => false, 'isAsleep' => false] + $entry;
    }

    /** @param array<string, mixed> $job */
    public static function end(array $job): ?int
    {
        return $job['since'] === null || $job['lease']['seconds'] === null ? null : $job['since'] + $job['lease']['seconds'];
    }

    /** @param array<string, mixed> $job */
    public static function isOver(array $job, int $now): bool
    {
        $end = self::end($job);
        return $end !== null && $end <= $now;
    }

    /** @param array<string, mixed> $job */
    public static function isLost(array $job): bool
    {
        return $job['isLost'];
    }

    /** @param array<string, mixed> $job */
    public static function isAsleep(array $job): bool
    {
        return $job['isAsleep'];
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    public static function sleep(array $job, bool $isAsleep): array
    {
        $job['isAsleep'] = $isAsleep;
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    public static function lose(array $job): array
    {
        $job['since'] = null;
        $job['isLost'] = true;
        return $job;
    }

    /**
     * Whether a failure of this worker says nothing to the queue.
     *
     * @param array<string, mixed>|null $job
     */
    public static function isKept(?array $job): bool
    {
        return $job !== null && $job['lease']['keeps'] && $job['isLost'];
    }

    /**
     * The entry of a job that is given once more.
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    public static function repeat(array $state, array $job, ?int $at = null): array
    {
        unset($job['since'], $job['isLost'], $job['isAsleep']);
        $job['attempts'] += $job['lease']['counts'] ? 1 : 0;
        $job['delivery'] = self::findNext($state, $job);
        $job['at'] = $at ?? $job['at'];
        return $job;
    }

    /**
     * No two deliveries of a job have the same number: what they draw at random would be the same.
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed> $job
     */
    private static function findNext(array $state, array $job): int
    {
        $last = $job['delivery'];
        foreach ([...$state['world']['queue'], ...$state['jobs']] as $one) {
            $last = $one['id'] === $job['id'] ? max($last, $one['delivery']) : $last;
        }
        return $last + 1;
    }

    /**
     * After a worker finished its job, or put it back as the last entry of the queue. What it does then has nothing
     * to do with the job any more: it loses its number.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    public static function giveUp(array $state, int $process, bool $isReleased): array
    {
        $job = $state['jobs'][$process];
        if ($isReleased) {
            $last = array_key_last($state['world']['queue']);
            $state['world']['queue'][$last]['delivery'] = self::findNext($state, $state['world']['queue'][$last]);
            if ($job['lease']['keeps']) {
                $state['world']['queue'][$last]['at'] = max(self::end($job) ?? 0, $state['world']['queue'][$last]['at']);
            }
        }
        if (!$job['isLost'] || !$job['lease']['isOwn']) {
            foreach ($state['jobs'] as $other => $one) {
                if ($other === $process || ($one['id'] === $job['id'] && !$job['lease']['isOwn'])) {
                    $state['jobs'][$other] = self::lose($one);
                }
            }
        }
        $state['jobs'][$process]['id'] = 0;
        return $state;
    }

    /**
     * @param array<string, mixed> $job
     * @return list<string>
     */
    public static function warn(array $job, int $now, int $workers): array
    {
        $notes = [];
        $lease = $job['lease'];
        if (self::isOver($job, $now)) {
            $notes[] = "The job {$job['name']} can run for longer than its {$lease['name']} of {$lease['seconds']} s, and the queue then gives it to another worker too" . ($workers < 2 ? '. This scenario has only one: workers: 2 shows what that does' : '');
        }
        if ($lease['timeout'] !== null && $job['since'] !== null && $now - $job['since'] > $lease['timeout']) {
            $notes[] = "The job {$job['name']} can run for longer than its timeout of {$lease['timeout']} s. The real worker would stop there and leave the job to another one, which is not modelled";
        }
        return $notes;
    }
}
