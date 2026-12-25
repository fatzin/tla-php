<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** A world with nobody else in it: programs that touch no database or queue. */
final class Plain implements Bridge
{
    public function call(string $operation, array $arguments, Interpreter $interpreter): mixed
    {
        if ($operation === 'now') {
            $interpreter->notes['The clock stands still at 2026-01-01 00:00:00 UTC'] = true;
        }
        return match ($operation) {
            'now' => 1_767_225_600,
            'sleep' => null,
            'dialect' => 'mysql',
            default => throw $interpreter->unsupported(match (true) {
                $operation === 'choose' => 'A random value',
                in_array($operation, ['begin', 'commit', 'rollback', 'savepoint', 'release', 'rollback_to', 'in_transaction', 'isolate', 'sql', 'statement', 'declare', 'rows', 'columns', 'next_number'], true) => 'A database',
                str_contains($operation, 'cache') => 'A cache',
                str_contains($operation, 'lock') => 'A lock',
                in_array($operation, ['push', 'waiting', 'failed'], true) => 'A queue',
                default => "The operation {$operation}",
            } . ' needs a scenario: a class with #[Scenario] that says who runs at the same time'),
        };
    }
}
