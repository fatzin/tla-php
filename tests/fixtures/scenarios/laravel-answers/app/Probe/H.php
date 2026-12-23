<?php

namespace App\Probe;

use Closure;

/** Small helpers the probes share. */
final class H
{
    /** The class of what the closure throws, or its value. */
    public static function t(Closure $do): mixed
    {
        try {
            return $do();
        } catch (\Throwable $error) {
            return 'THREW ' . $error::class;
        }
    }

    /** The message of what the closure throws. */
    public static function m(Closure $do): mixed
    {
        try {
            return $do();
        } catch (\Throwable $error) {
            return $error->getMessage();
        }
    }

    /** What the world knows of the queue and the log. */
    public static function state(): array
    {
        return ['log' => \TlaPhp\Php\Model::recorded('log'), 'failed' => \TlaPhp\Php\Model::failed(), 'waiting' => \TlaPhp\Php\Model::waiting()];
    }

    /** Seconds since the simulated clock started. */
    public static function at(): int
    {
        return now()->getTimestamp() - 1767225600;
    }

    /** Ends the scenario with what it saw, for the test that reads it. */
    public static function answer(mixed $seen): never
    {
        throw new \Error('RESULT ' . json_encode($seen, JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
