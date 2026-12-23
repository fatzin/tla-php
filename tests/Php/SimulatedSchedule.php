<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use TlaPhp\Php\Run\World\Blocked;
use TlaPhp\Php\Run\World\Database;
use TlaPhp\Php\Run\World\DatabaseFailure;
use TlaPhp\Php\Run\World\PostgresDatabase;
use TlaPhp\Php\Run\World\Sql;

/**
 * Runs the statements of two processes on the database of scenarios, one after the other,
 * and answers as MySQL would: ['ok', value], ['fail', error number] or ['wait'].
 * scripts/compare-with-mysql.php runs the same statements on a real server, and
 * scripts/compare-with-postgres.php those of PostgreSQL, whose errors have a text for a number.
 */
final class SimulatedSchedule
{
    public const array TABLES = [
        'a' => 'id INT AUTO_INCREMENT PRIMARY KEY, u INT NULL UNIQUE, v INT NOT NULL DEFAULT 0, s VARCHAR(5) NULL',
        'b' => 'id INT AUTO_INCREMENT PRIMARY KEY, a_id INT NOT NULL, n INT NULL, UNIQUE (a_id, n), FOREIGN KEY (a_id) REFERENCES a(id)',
    ];
    public const array POSTGRES_TABLES = [
        'a' => 'id SERIAL PRIMARY KEY, u INT NULL UNIQUE, v INT NOT NULL DEFAULT 0, s VARCHAR(5) NULL',
        'b' => 'id SERIAL PRIMARY KEY, a_id INT NOT NULL REFERENCES a(id), n INT NULL, UNIQUE (a_id, n)',
        'c' => 'id SERIAL PRIMARY KEY, a_id INT NULL REFERENCES a(id) ON DELETE CASCADE, n INT NULL',
    ];

    private Database $database;
    /** @var array<int, string> the statements that wait, by process */
    private array $waiting = [];

    public function __construct(string $isolation, bool $countsFound = false, private readonly bool $isPostgres = false)
    {
        $this->database = $isPostgres ? new PostgresDatabase() : new Database();
        $this->database->isolation = $isolation;
        $this->database->countsFound = $countsFound;
        $column = static fn (string $type, bool $nullable = true, mixed $default = null) => ['type' => $type, 'nullable' => $nullable, 'default' => $default, 'unsigned' => false, 'scale' => 0];
        $this->database->declare('a', ['id' => $column('int', false), 'u' => $column('int'), 'v' => $column('int', false, 0), 's' => $column('string')], 'id', [['u']]);
        $this->database->declare('b', ['id' => $column('int', false), 'a_id' => $column('int', false), 'n' => $column('int')], 'id', [['a_id', 'n']], [['column' => 'a_id', 'table' => 'a', 'on' => 'id', 'delete' => 'restrict']]);
        if ($isPostgres) {
            $this->database->declare('c', ['id' => $column('int', false), 'a_id' => $column('int'), 'n' => $column('int')], 'id', [], [['column' => 'a_id', 'table' => 'a', 'on' => 'id', 'delete' => 'cascade']]);
        }
    }

    /** @return list<mixed> */
    public function run(int $process, string $sql): array
    {
        $answer = $this->attempt($process, $sql);
        if ($answer === ['wait']) {
            $this->waiting[$process] = $sql;
        }
        return $answer;
    }

    /** @return array<int, list<mixed>> the answers of the statements that no longer wait */
    public function settle(): array
    {
        $answers = [];
        foreach ($this->waiting as $process => $sql) {
            $answer = $this->attempt($process, $sql);
            if ($answer !== ['wait']) {
                unset($this->waiting[$process]);
                $answers[$process] = $answer;
            }
        }
        return $answers;
    }

    /** @return array<string, list<array<string, mixed>>> */
    public function getRows(): array
    {
        return array_map(fn (string $table) => array_values($this->database->getCommitted($table)), array_combine(array_keys($this->database->schema), array_keys($this->database->schema)));
    }

    /** Values as text: PDO gives a SUM as a string, for example. */
    public static function normalize(mixed $value): mixed
    {
        return match (true) {
            is_bool($value) => (string) (int) $value,
            is_array($value) => array_map(self::normalize(...), $value),
            $value === null => null,
            is_numeric($value) => (string) ($value + 0),
            default => (string) $value,
        };
    }

    /** @return list<mixed> */
    private function attempt(int $process, string $sql): array
    {
        $saved = $this->database->state;
        try {
            $value = match (true) {
                $sql === 'BEGIN' => $this->database->begin($process),
                $sql === 'COMMIT' => $this->database->commit($process),
                $sql === 'ROLLBACK' => $this->database->rollBack($process),
                str_starts_with($sql, 'SAVEPOINT') => $this->database->savepoint($process),
                str_starts_with($sql, 'ROLLBACK TO') => $this->database->rollBackToSavepoint($process),
                default => $this->database->run($process, Sql::parse($sql)),
            };
        } catch (DatabaseFailure $failure) {
            if ($this->isPostgres) {
                return ['fail', $failure->sqlState];
            }
            return ['fail', preg_match('/: (\d{4}) /', $failure->getMessage(), $match) === 1 ? (int) $match[1] : $failure->getMessage()];
        } catch (Blocked $blocked) {
            $this->database->state = $blocked->state ?? $saved;
            return ['wait'];
        }
        // What an INSERT answers depends on the driver; the rows are compared.
        return ['ok', match (true) {
            str_starts_with($sql, 'COMMIT') => null,
            str_starts_with($sql, 'INSERT') => $value['rows'] ?? $value['count'],
            $sql === 'BEGIN' || $sql === 'ROLLBACK' || str_starts_with($sql, 'SAVEPOINT') || str_starts_with($sql, 'ROLLBACK TO') => null,
            default => $value,
        }];
    }
}
