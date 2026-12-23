<?php

namespace App;

use App\Entity\Named;

final class Log
{
    /** @var list<mixed> */
    public static array $lines = [];
    /** What the listeners do besides writing here, by event. @var array<string, \Closure> */
    public static array $actions = [];

    public static function add(string $what, ?array $changes = null): void
    {
        if ($changes !== null) {
            ksort($changes);
            $what .= ' ' . json_encode(array_map(fn ($change) => is_array($change) ? array_map(self::show(...), $change) : self::show($change), $changes));
        }
        self::$lines[] = $what;
    }
    public static function show(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \DateTimeInterface => 'a time',
            $value instanceof \BackedEnum => 'the case ' . $value->name,
            $value instanceof \Doctrine\Common\Collections\Collection => 'a collection',
            is_object($value) => $value->name ?? 'an object',
            default => $value,
        };
    }
    /** Runs what a case wants done when it is told of an event. */
    public static function act(string $event, object $args): void
    {
        $action = self::$actions[$event] ?? null;
        if ($action !== null) {
            $action($args);
        }
    }
}
