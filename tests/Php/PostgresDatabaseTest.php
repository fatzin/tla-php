<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\Run\World\DatabaseFailure;
use TlaPhp\Php\Run\World\PostgresDatabase;
use TlaPhp\Php\Run\World\Sql;

/** The database of scenarios answers as a real PostgreSQL 16 did: see scripts/compare-with-postgres.php. */
final class PostgresDatabaseTest extends TestCase
{
    use ShopTables;

    protected function tearDown(): void
    {
        Sql::$isPostgres = false;
    }

    /** @param list<string> $setup */
    private function start(string $isolation, array $setup): SimulatedSchedule
    {
        $schedule = new SimulatedSchedule($isolation, isPostgres: true);
        foreach ($setup as $sql) {
            $schedule->run(0, $sql);
        }
        return $schedule;
    }

    #[DataProvider('isolations')]
    public function testAnswersAsPostgresDid(string $isolation): void
    {
        $schedules = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/postgres/schedules.json'), true, 512, JSON_THROW_ON_ERROR)[$isolation];
        self::assertGreaterThan(100, count($schedules));
        foreach ($schedules as $number => ['setup' => $setup, 'steps' => $steps, 'rows' => $rows]) {
            $schedule = $this->start($isolation, $setup);
            $log = "schedule {$number}\n" . implode("\n", $setup);
            foreach ($steps as [$process, $sql, $answer, $settled]) {
                $log .= "\nP{$process} {$sql}";
                self::assertSame(SimulatedSchedule::normalize($answer), SimulatedSchedule::normalize($schedule->run($process, $sql)), $log);
                self::assertSame(SimulatedSchedule::normalize($settled), SimulatedSchedule::normalize($schedule->settle()), "{$log}\nwhat waited");
            }
            self::assertSame(SimulatedSchedule::normalize($rows), SimulatedSchedule::normalize($schedule->getRows()), $log);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function isolations(): iterable
    {
        foreach (['read committed', 'repeatable read', 'serializable'] as $isolation) {
            yield $isolation => [$isolation];
        }
    }

    /** What PDO gave for each of these, in order: values with their types, and the messages of errors. */
    public function testAnswersTheStatementsAsPostgresDoes(): void
    {
        $database = $this->makeTables();
        $answers = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/postgres/statements.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertGreaterThan(60, count($answers));
        foreach ($answers as [$sql, $expected]) {
            try {
                $answer = $database->run(1, Sql::parse($sql));
                $answer = isset($answer['ids']) ? $answer['rows'] ?? $answer['count'] : $answer;
            } catch (DatabaseFailure $failure) {
                $answer = $database->refuse(1, $failure)->getMessage();
            }
            self::assertSame($expected, $answer, $sql);
        }
    }

    private function makeTables(): PostgresDatabase
    {
        $column = static fn (string $type, array $more = []): array => $more + ['type' => $type, 'nullable' => true, 'default' => null, 'unsigned' => false, 'scale' => 2];
        $database = new PostgresDatabase();
        $id = $column('int', ['nullable' => false, 'size' => 4]);
        $database->declare('u', [
            'id' => $id, 'email' => $column('string', ['isFolded' => true]), 'code' => $column('string', ['size' => 5]), 'at' => $column('datetime'), 'day' => $column('date'), 'price' => $column('decimal', ['size' => 8]),
            'boss' => $column('int', ['size' => 4]), 'big' => $column('int', ['size' => 8]), 'active' => $column('int', ['size' => 1, 'isBool' => true, 'nullable' => false, 'default' => true]),
            'kind' => $column('string', ['size' => 10, 'allowed' => ['a', 'b']]), 'rate' => $column('float'),
        ], 'id', [['email'], ['code']]);
        $database->declare('p', ['id' => $id, 'u_id' => $column('int', ['size' => 4]), 'title' => $column('string', ['size' => 50, 'nullable' => false])], 'id', [], [['column' => 'u_id', 'table' => 'u', 'on' => 'id', 'delete' => 'cascade']]);

        return $database;
    }

    /** Every row of an UPDATE is found with what was there when it began, also when it waited. */
    public function testAStatementThatWaitedReadsTheRestAsItWas(): void
    {
        $schedule = $this->start('read committed', ['INSERT INTO a (u, v) VALUES (1, 1), (2, 5)']);
        $schedule->run(1, 'BEGIN');
        $schedule->run(1, 'UPDATE a SET v = 10 WHERE id = 1');
        $schedule->run(1, 'UPDATE a SET v = 20 WHERE id = 2');
        self::assertSame(['wait'], $schedule->run(2, 'UPDATE a SET v = v + (SELECT v FROM a WHERE id = 2) WHERE id = 1'));
        $schedule->run(1, 'COMMIT');
        self::assertSame([2 => ['ok', 1]], $schedule->settle());
        self::assertSame([15, 20], array_column($schedule->getRows()['a'], 'v'));
    }

    public function testAnErrorEndsTheTransactionAndACommitSaysNothing(): void
    {
        $schedule = $this->start('read committed', ['INSERT INTO a (u, v) VALUES (1, 1)']);
        $schedule->run(1, 'BEGIN');
        self::assertSame(['ok', 1], $schedule->run(1, 'UPDATE a SET v = 7 WHERE id = 1'));
        self::assertSame(['fail', '23505'], $schedule->run(1, 'INSERT INTO a (u) VALUES (1)'));
        self::assertSame(['fail', '25P02'], $schedule->run(1, 'SELECT * FROM a'));
        // Its locks are gone already.
        self::assertSame(['ok', 1], $schedule->run(2, 'UPDATE a SET v = 8 WHERE id = 1'));
        self::assertSame(['ok', null], $schedule->run(1, 'COMMIT'));
        self::assertSame([8], array_column($schedule->getRows()['a'], 'v'));
    }

    public function testOnlyOneOfTwoThatReadWhatTheOtherWritesIsSerialized(): void
    {
        foreach (['repeatable read' => [0, 0], 'serializable' => [0, 1]] as $isolation => $expected) {
            $schedule = $this->start($isolation, ['INSERT INTO a (u, v) VALUES (1, 1), (2, 1)']);
            foreach ([1, 2] as $process) {
                $schedule->run($process, 'BEGIN');
                self::assertSame(['ok', [['s' => 2]]], $schedule->run($process, 'SELECT SUM(v) AS s FROM a'));
            }
            foreach ([1, 2] as $process) {
                self::assertSame(['ok', 1], $schedule->run($process, "UPDATE a SET v = 0 WHERE id = {$process}"));
            }
            self::assertSame(['ok', null], $schedule->run(1, 'COMMIT'));
            self::assertSame($isolation === 'serializable' ? ['fail', '40001'] : ['ok', null], $schedule->run(2, 'COMMIT'));
            self::assertSame($expected, array_column($schedule->getRows()['a'], 'v'));
        }
    }

    public function testASessionLockOutlivesTheTransaction(): void
    {
        $schedule = $this->start('read committed', []);
        $schedule->run(1, 'BEGIN');
        self::assertSame(['ok', [['pg_try_advisory_lock' => true]]], $schedule->run(1, 'SELECT pg_try_advisory_lock(1)'));
        self::assertSame(['ok', [['pg_try_advisory_xact_lock' => true]]], $schedule->run(1, 'SELECT pg_try_advisory_xact_lock(2)'));
        $schedule->run(1, 'COMMIT');
        self::assertSame(['ok', [['pg_try_advisory_lock' => false]]], $schedule->run(2, 'SELECT pg_try_advisory_lock(1)'));
        self::assertSame(['ok', [['pg_try_advisory_lock' => true]]], $schedule->run(2, 'SELECT pg_try_advisory_lock(2)'));
        self::assertSame(['ok', [['pg_advisory_unlock' => true]]], $schedule->run(1, 'SELECT pg_advisory_unlock(1)'));
        self::assertSame(['ok', [['pg_try_advisory_lock' => true]]], $schedule->run(2, 'SELECT pg_try_advisory_lock(1)'));
    }

    /** JSON, and statements that join tables to the one they change. */
    public function testReadsDocumentsAndChangesJoinedTables(): void
    {
        Sql::$isPostgres = true;
        $this->checkDocuments(new PostgresDatabase(), 'postgres');
    }
}
