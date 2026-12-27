<?php

declare(strict_types=1);

namespace TlaPhp\Php;

/**
 * What a scenario can say about the world around the application. `tla php`
 * gives these methods their meaning; called for real, they only throw.
 */
final class Model
{
    /** Tries every value: each execution goes on with one of them. */
    public static function choose(array $values): mixed
    {
        throw self::outside();
    }

    /** Tries both going on and throwing. */
    public static function mayThrow(\Throwable $exception): void
    {
        throw self::outside();
    }

    /**
     * Asks another system for something, and gives what the closure returns, which stands for its work. With `failures` in
     * #[Scenario] or `--failures 1` the call may also fail with the exception: before the work, or after it with the answer lost.
     */
    public static function call(string $what, \Closure $work, \Throwable $exception): mixed
    {
        throw self::outside();
    }

    /** A point where the other processes may run: a call to another system, for example. */
    public static function step(string $what): void
    {
        throw self::outside();
    }

    /** Lets time pass for everyone. */
    public static function passTime(int $seconds): void
    {
        throw self::outside();
    }

    /** Adds to a list the world outside keeps: the charges a payment provider made, the mails sent. */
    public static function record(string $list, mixed $value = null): void
    {
        throw self::outside();
    }

    /** What was recorded in a list, by every process. */
    public static function recorded(string $list): array
    {
        throw self::outside();
    }

    /**
     * Declares a table: its unique keys, each a list of columns, its automatic
     * id, and its columns by name with a type (int, unsigned, string, decimal,
     * float, bool, datetime, json; `?` in front allows null).
     */
    public static function table(string $table, array $columns = [], array $unique = [], ?string $id = 'id'): void
    {
        throw self::outside();
    }

    /**
     * Makes the tables that SQL says: the text of its statements, or the path of a file with them, from the directory of the
     * project. What it inserts is there too, so a dump of mysqldump or pg_dump will do. Call it in setUp().
     */
    public static function schema(string $sql): void
    {
        throw self::outside();
    }

    /** Adds a row to a table and returns its id. */
    public static function insert(string $table, array $row): mixed
    {
        throw self::outside();
    }

    /** The committed rows of a table. */
    public static function rows(string $table): array
    {
        throw self::outside();
    }

    /** The jobs or messages waiting in the queues, as class names. */
    public static function waiting(): array
    {
        throw self::outside();
    }

    /** The jobs or messages that failed for good, as class names. */
    public static function failed(): array
    {
        throw self::outside();
    }

    private static function outside(): \LogicException
    {
        return new \LogicException('TlaPhp\Php\Model only works in a scenario run by `tla php`');
    }
}
