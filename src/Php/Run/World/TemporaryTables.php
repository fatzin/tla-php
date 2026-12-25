<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/**
 * The tables of CREATE TEMPORARY TABLE, which only the connection that made them sees: Doctrine makes one for each
 * UPDATE and DELETE of an entity that inherits. Each is a table like the others here, with a name of its own for each
 * process, which takes the place of the one in the statements of that process.
 */
final class TemporaryTables
{
    private const string MADE = '/^\s*create\s+(?:temporary|temp)\s+table\s+(if\s+not\s+exists\s+)?[`"]?(\w+)[`"]?\s*(\(.*)$/is';
    private const string DROPPED = '/^\s*drop\s+(temporary\s+)?table\s+(?:if\s+exists\s+)?[`"]?(\w+)[`"]?\s*;?\s*$/i';

    /**
     * Makes or drops one.
     *
     * @param array<string, mixed> $state of the world, with the names by process in `temporary`
     * @param \Closure(string): list<string> $make runs a CREATE TABLE
     * @return list<string>|null what the model leaves out, or null when the statement is about another table
     */
    public static function change(Database $database, array &$state, int $process, string $sql, \Closure $make): ?array
    {
        if (preg_match(self::MADE, $sql, $match) === 1) {
            [, $mayExist, $name, $rest] = $match;
            if (preg_match('/\)[^()]*\b(?:select|on\s+commit)\b/i', $rest) === 1) {
                throw new NotModelled('A temporary table that is filled as it is made, or that a commit ends, is not modelled');
            }
            if (isset($state['temporary'][$process][strtolower($name)])) {
                return $mayExist !== '' ? [] : throw new DatabaseFailure('table', $database instanceof PostgresDatabase
                    ? "SQLSTATE[42P07]: Duplicate table: 7 ERROR:  relation \"{$name}\" already exists"
                    : "SQLSTATE[42S01]: Base table or view already exists: 1050 Table '{$name}' already exists", $database instanceof PostgresDatabase ? '42P07' : '42S01');
            }
            $own = self::nameFor($name, $process);
            // In another order of the steps it was made already. How it is belongs to no state, and what is in it does.
            unset($database->schema[$own]);
            $notes = $make("CREATE TABLE {$own} {$rest}");
            // Going back in PostgreSQL takes away what was made since the beginning, too.
            $state['temporary'][$process][strtolower($name)] = $database instanceof PostgresDatabase && $database->isOpen($process);
            ksort($state['temporary']);
            return $notes;
        }
        if (preg_match(self::DROPPED, $sql, $match) === 1 && isset($state['temporary'][$process][strtolower($match[2])])) {
            $database->state = self::without($database->state, self::nameFor($match[2], $process));
            unset($state['temporary'][$process][strtolower($match[2])]);
            $state = self::tidy($state, $process);
            return [];
        }
        return null;
    }

    /**
     * A statement with the names of the tables that the process has for itself.
     *
     * @param array<string, mixed> $state
     */
    public static function rename(array $state, int $process, string $sql): string
    {
        $names = $state['temporary'][$process] ?? [];
        return $names === [] ? $sql : (string) preg_replace_callback(
            "/'(?:[^'\\\\]|\\\\.|'')*'|\\b(?:" . implode('|', array_map(preg_quote(...), array_keys($names))) . ')\b/is',
            static fn (array $match) => $match[0][0] === "'" ? $match[0] : self::nameFor($match[0], $process),
            $sql,
        );
    }

    /**
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    public static function endTransaction(Database $database, array $state, int $process, bool $isKept): array
    {
        foreach ($state['temporary'][$process] as $name => $isInside) {
            if ($isInside && !$isKept) {
                $database->state = self::without($database->state, self::nameFor((string) $name, $process));
                unset($state['temporary'][$process][$name]);
            } else {
                $state['temporary'][$process][$name] = false;
            }
        }
        return self::tidy($state, $process);
    }

    /**
     * The connection closes, and its tables go.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    public static function leave(array $state, int $process): array
    {
        foreach (array_keys($state['temporary'][$process] ?? []) as $name) {
            $state['db'] = self::without($state['db'], self::nameFor((string) $name, $process));
        }
        unset($state['temporary'][$process]);
        return self::tidy($state, $process);
    }

    /** A text with the names as the program writes them. */
    public static function show(string $text): string
    {
        return str_contains($text, '__of_') ? (string) preg_replace('/__of_\d+/', '', $text) : $text;
    }

    private static function nameFor(string $name, int $process): string
    {
        return strtolower($name) . "__of_{$process}";
    }

    /**
     * @param array<string, mixed> $db
     * @return array<string, mixed>
     */
    private static function without(array $db, string $table): array
    {
        unset($db['tables'][$table], $db['next'][$table], $db['row'][$table]);
        foreach ($db['tx'] as $process => $transaction) {
            unset($db['tx'][$process]['writes'][$table]);
            foreach ($transaction['saved'] ?? [] as $at => $saved) {
                unset($db['tx'][$process]['saved'][$at][0][$table]);
            }
            if (is_array($transaction['snapshot'] ?? null)) {
                unset($db['tx'][$process]['snapshot'][$table]);
            }
        }
        foreach (array_keys($db['locks']) as $key) {
            if (str_starts_with((string) $key, "{$table}#")) {
                unset($db['locks'][$key]);
            }
        }
        return $db;
    }

    /**
     * Two states are the same when neither has such a table, whatever was there before.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private static function tidy(array $state, int $process): array
    {
        if (($state['temporary'][$process] ?? null) === []) {
            unset($state['temporary'][$process]);
        }
        if (($state['temporary'] ?? null) === []) {
            unset($state['temporary']);
        }
        return $state;
    }
}
