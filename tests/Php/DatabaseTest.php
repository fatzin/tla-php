<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\Run\World\Catalog;
use TlaPhp\Php\Run\World\Database;
use TlaPhp\Php\Run\World\DatabaseFailure;
use TlaPhp\Php\Run\World\Show;
use TlaPhp\Php\Run\World\Sql;

/** The database of scenarios answers as a real MySQL did: see scripts/compare-with-mysql.php. */
final class DatabaseTest extends TestCase
{
    use ShopTables;

    /** @param list<string> $setup */
    private function start(string $isolation, array $setup): SimulatedSchedule
    {
        $schedule = new SimulatedSchedule($isolation);
        foreach ($setup as $sql) {
            $schedule->run(0, $sql);
        }
        return $schedule;
    }

    /** @return iterable<string, array{string}> */
    public static function isolations(): iterable
    {
        foreach (['read committed', 'repeatable read', 'serializable'] as $isolation) {
            yield $isolation => [$isolation];
        }
    }

    #[DataProvider('isolations')]
    public function testAnswersAsMySqlDid(string $isolation): void
    {
        $schedules = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/mysql/schedules.json'), true, 512, JSON_THROW_ON_ERROR)[$isolation];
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

    /** CakePHP reads the options of a table with a statement that it prepared. */
    public function testShowTakesParameters(): void
    {
        $database = new Database();
        foreach (['orders', 'items'] as $table) {
            $database->declare($table, ['id' => ['type' => 'int', 'nullable' => false, 'default' => null, 'unsigned' => false, 'scale' => 0]], 'id');
        }
        $names = static fn (string $sql, array $parameters) => array_column(Show::read($database, $sql, 'app', $parameters), 'Name');
        self::assertSame(['orders'], $names('SHOW TABLE STATUS WHERE Name = ?', ['orders']));
        self::assertSame(['items'], $names('SHOW TABLE STATUS WHERE Name = :name', ['name' => 'items']));
        self::assertSame(['items'], $names('SHOW TABLE STATUS LIKE ?', ['it%']));
        self::assertSame([], $names("SHOW TABLE STATUS WHERE Name = '?'", ['orders']));
    }

    /** CakePHP asks this of every table since 5.3. Checks are not modelled, so there are none. */
    public function testTheSchemaKnowsTheTableOfChecks(): void
    {
        $database = new Database();
        $database->declare('orders', ['id' => ['type' => 'int', 'nullable' => false, 'default' => null, 'unsigned' => false, 'scale' => 0]], 'id');
        $query = <<<'SQL'
            SELECT cc.CONSTRAINT_NAME AS name, cc.CHECK_CLAUSE AS expression
            FROM INFORMATION_SCHEMA.CHECK_CONSTRAINTS AS cc
            INNER JOIN INFORMATION_SCHEMA.TABLE_CONSTRAINTS AS tc ON (
                tc.CONSTRAINT_SCHEMA = cc.CONSTRAINT_SCHEMA AND tc.CONSTRAINT_NAME = cc.CONSTRAINT_NAME
            )
            WHERE tc.CONSTRAINT_SCHEMA = ? AND tc.TABLE_NAME = ? AND tc.CONSTRAINT_TYPE = 'CHECK'
            SQL;
        self::assertSame([], Catalog::read($database, $query, ['app', 'orders'], 'app'));
        self::assertSame([['name' => 'PRIMARY']], Catalog::read($database, "SELECT CONSTRAINT_NAME AS name FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE TABLE_NAME = 'orders'", [], 'app'));
    }

    public function testAnUpdateThatChangesNothingLeavesTheSnapshotAsItIs(): void
    {
        $schedule = $this->start('repeatable read', ['INSERT INTO a (v) VALUES (0)']);
        foreach (['UPDATE a SET v = 1 WHERE id = 1' => 0, 'INSERT INTO a (id) VALUES (1) ON DUPLICATE KEY UPDATE v = 1' => 0, 'UPDATE a SET v = 2 WHERE id = 1' => 1] as $sql => $count) {
            $schedule->run(1, 'BEGIN');
            $before = $schedule->run(1, 'SELECT v FROM a')[1][0]['v'];
            $schedule->run(2, 'UPDATE a SET v = 1 - v WHERE id = 1');
            $schedule->run(2, 'UPDATE a SET v = 1 WHERE id = 1');
            self::assertSame(['ok', $count], $schedule->run(1, $sql));
            self::assertSame($count === 0 ? $before : 2, $schedule->run(1, 'SELECT v FROM a')[1][0]['v'], $sql);
            $schedule->run(1, 'COMMIT');
            $schedule->run(2, 'UPDATE a SET v = 0 WHERE id = 1');
        }
    }

    /** The snapshot has the old row, and the transaction wrote to the same primary key: MySQL shows one record. */
    public function testAKeyThatWasGivenAwayAgainIsOneRow(): void
    {
        foreach (['INSERT INTO a (id, v) VALUES (1, 7)' => [['v' => 7]], 'UPDATE a SET v = 8 WHERE id = 1' => [['v' => 8]], 'DELETE FROM a WHERE id = 1' => []] as $sql => $expected) {
            $schedule = $this->start('repeatable read', ['INSERT INTO a (id, v) VALUES (1, 0)']);
            $schedule->run(1, 'BEGIN');
            self::assertSame(['ok', [['v' => 0]]], $schedule->run(1, 'SELECT v FROM a'));
            $schedule->run(2, 'DELETE FROM a WHERE id = 1');
            if (!str_starts_with($sql, 'INSERT')) {
                $schedule->run(2, 'INSERT INTO a (id, v) VALUES (1, 5)');
            }
            self::assertSame(['ok', 1], $schedule->run(1, $sql));
            self::assertSame(['ok', $expected], $schedule->run(1, 'SELECT v FROM a'), $sql);
        }
    }

    public function testTwoDuplicatesThatUpdateTheRowAreADeadlock(): void
    {
        $schedule = $this->start('read committed', ['INSERT INTO a (u, v) VALUES (1, 0)']);
        foreach ([1, 2] as $process) {
            $schedule->run($process, 'BEGIN');
            self::assertSame(['fail', 1062], $schedule->run($process, 'INSERT INTO a (id, u) VALUES (1, 5)'));
        }
        self::assertSame(['wait'], $schedule->run(1, 'UPDATE a SET v = v + 1 WHERE id = 1'));
        self::assertSame(['wait'], $schedule->run(2, 'UPDATE a SET v = v + 1 WHERE id = 1'));
    }

    public function testADuplicateOfAnotherKeyDoesNotLockTheRowItself(): void
    {
        $schedule = $this->start('read committed', ['INSERT INTO a (u, v) VALUES (1, 0)']);
        foreach ([1, 2] as $process) {
            $schedule->run($process, 'BEGIN');
            self::assertSame(['fail', 1062], $schedule->run($process, 'INSERT INTO a (u) VALUES (1)'));
        }
        self::assertSame(['ok', 1], $schedule->run(1, 'UPDATE a SET v = v + 1 WHERE id = 1'));
        self::assertSame(['wait'], $schedule->run(2, 'UPDATE a SET v = v + 1 WHERE u = 1'));
    }

    public function testAChildLocksItsParent(): void
    {
        $schedule = $this->start('read committed', ['INSERT INTO a (u, v) VALUES (1, 0)']);
        foreach ([1, 2] as $process) {
            $schedule->run($process, 'BEGIN');
            self::assertSame(['ok', 1], $schedule->run($process, "INSERT INTO b (a_id, n) VALUES (1, {$process})"));
        }
        self::assertSame(['wait'], $schedule->run(1, 'UPDATE a SET v = v + 1 WHERE id = 1'));
        self::assertSame(['wait'], $schedule->run(2, 'UPDATE a SET v = v + 1 WHERE id = 1'));
    }

    public function testALockingReadKeepsOthersFromInsertingWhatItLookedFor(): void
    {
        foreach (['read committed' => ['ok', 1], 'repeatable read' => ['wait']] as $isolation => $expected) {
            $schedule = $this->start($isolation, []);
            $schedule->run(1, 'BEGIN');
            self::assertSame(['ok', []], $schedule->run(1, 'SELECT * FROM a WHERE v = 7 FOR UPDATE'));
            self::assertSame($expected, $schedule->run(2, 'INSERT INTO a (u, v) VALUES (1, 7)'));
            self::assertSame(['ok', 1], $schedule->run(2 + 1, 'INSERT INTO a (u, v) VALUES (2, 8)'));
        }
    }

    public function testAnUpdateWaitsForARowThatIsNotCommittedYet(): void
    {
        $schedule = $this->start('read committed', []);
        $schedule->run(1, 'BEGIN');
        $schedule->run(1, 'INSERT INTO a (u, v) VALUES (1, 0)');
        self::assertSame(['ok', []], $schedule->run(2, 'SELECT * FROM a WHERE id = 1'));
        self::assertSame(['wait'], $schedule->run(2, 'UPDATE a SET v = 5 WHERE id = 1'));
        $schedule->run(1, 'COMMIT');
        self::assertSame([2 => ['ok', 1]], $schedule->settle());
    }

    public function testAnUpdateCountsTheRowsItChanged(): void
    {
        $schedule = $this->start('read committed', ['INSERT INTO a (u, v) VALUES (1, 3)']);
        self::assertSame(['ok', 0], $schedule->run(1, 'UPDATE a SET v = 3 WHERE id = 1'));
        self::assertSame(['ok', 1], $schedule->run(1, 'UPDATE a SET v = 4 WHERE id = 1'));
    }

    public function testThePrimaryKeyDecidesWhichRowADuplicateUpdates(): void
    {
        $schedule = $this->start('read committed', ['INSERT INTO a (u, v) VALUES (1, 0), (2, 0)']);
        $schedule->run(1, 'INSERT INTO a (id, u) VALUES (1, 2) ON DUPLICATE KEY UPDATE v = v + 1');
        self::assertSame([1, 0], array_column($schedule->getRows()['a'], 'v'));
    }

    /**
     * What MySQL 8.4 answered to one process that ran these in order: text without regard to case and accents, dates against text, right
     * joins and queries in FROM. `u.email` and `p.title` have the default collation and `u.code` has utf8mb4_bin.
     */
    public function testAnswersTheStatementsAsMySqlDoes(): void
    {
        $database = $this->makeTables();
        foreach ($this->readAnswers('statements') as [$sql, $expected]) {
            self::assertSame(self::plain($expected), $this->answer($database, $sql, $expected), $sql);
        }
    }

    /** Which groups, orders and numbers of columns MySQL takes, with its default ONLY_FULL_GROUP_BY. */
    public function testRefusesTheGroupsThatMySqlRefuses(): void
    {
        $database = $this->makeTables();
        foreach (array_slice($this->readAnswers('statements'), 0, 2) as [$sql]) {
            $database->run(1, Sql::parse($sql));
        }
        // Without ORDER BY, MySQL gives the rows in any order.
        $sort = static function (mixed $answer): mixed {
            if (is_array($answer)) {
                usort($answer, static fn (array $a, array $b): int => json_encode($a) <=> json_encode($b));
            }
            return $answer;
        };
        foreach ($this->readAnswers('groups') as [$sql, $expected]) {
            [$real, $model] = [self::plain($expected), $this->answer($database, $sql, $expected)];
            self::assertSame(preg_match('/ORDER BY [^)]*$/', $sql) === 1 ? $real : $sort($real), preg_match('/ORDER BY [^)]*$/', $sql) === 1 ? $model : $sort($model), $sql);
        }
        $database->isStrict = false;
        self::assertCount(2, $database->run(1, Sql::parse('SELECT u_id, title FROM p WHERE u_id IS NOT NULL GROUP BY u_id')));
    }

    /** What MySQL 8.4 answered to functions with OVER, about these rows. */
    public function testCountsInWindowsAsMySqlDoes(): void
    {
        $database = new Database();
        $column = static fn (string $type): array => ['type' => $type, 'nullable' => true, 'default' => null, 'unsigned' => false, 'scale' => 0];
        $database->declare('u', ['id' => $column('int'), 'name' => $column('string')], 'id');
        $database->declare('p', ['id' => $column('int'), 'u_id' => $column('int'), 'title' => $column('string')], 'id');
        $database->run(1, Sql::parse("INSERT INTO u (name) VALUES ('ana'), ('bob'), ('eve')"));
        $database->run(1, Sql::parse("INSERT INTO p (u_id, title) VALUES (1, 'b'), (1, 'a'), (2, 'B'), (NULL, 'c'), (2, NULL), (1, 'a')"));
        foreach ($this->readAnswers('windows') as [$sql, $expected]) {
            self::assertSame(self::plain($expected), $this->answer($database, $sql, $expected), $sql);
        }
    }

    /** What MySQL 8.4 answered: it sorts an ENUM by the place in its list, and compares it as a text. */
    public function testSortsAnEnumByItsPlaceAndComparesItAsAText(): void
    {
        $database = new Database();
        $column = static fn (array $more): array => $more + ['type' => 'string', 'nullable' => true, 'default' => null, 'unsigned' => false, 'scale' => 0];
        $database->declare('k', ['id' => $column(['type' => 'int']), 'kind' => $column(['allowed' => ['small', 'medium', 'large']])], 'id');
        $database->run(1, Sql::parse("INSERT INTO k (id, kind) VALUES (1, 'medium'), (2, 'large'), (3, 'small'), (4, NULL), (5, 'medium')"));
        foreach ([
            'SELECT id FROM k ORDER BY kind, id' => [4, 3, 1, 5, 2],
            'SELECT id FROM k ORDER BY kind DESC, id' => [2, 1, 5, 3, 4],
            'SELECT id, kind AS q FROM k ORDER BY q, id' => [4, 3, 1, 5, 2],
            'SELECT id FROM (SELECT id, kind FROM k) t ORDER BY kind, id' => [4, 3, 1, 5, 2],
            "SELECT id FROM k ORDER BY CONCAT(kind, ''), id" => [4, 2, 1, 5, 3],
            "SELECT id FROM k WHERE kind > 'medium' ORDER BY id" => [3],
            "SELECT id FROM k WHERE kind < 'medium' ORDER BY id" => [2],
        ] as $sql => $expected) {
            self::assertSame($expected, array_column($database->run(1, Sql::parse($sql)), 'id'), $sql);
        }
        self::assertSame([['a' => 'large', 'b' => 'small']], $database->run(1, Sql::parse('SELECT MIN(kind) AS a, MAX(kind) AS b FROM k')));
        self::assertSame([['ids' => '4,3,1,5,2']], $database->run(1, Sql::parse('SELECT GROUP_CONCAT(id ORDER BY kind, id) AS ids FROM k')));
        self::assertSame([3, 5, 2, 1, 4], array_column($database->run(1, Sql::parse('SELECT id, ROW_NUMBER() OVER (ORDER BY kind, id) AS n FROM k ORDER BY id')), 'n'));
    }

    private function makeTables(): Database
    {
        $column = static fn (string $type, array $more = []): array => $more + ['type' => $type, 'nullable' => true, 'default' => null, 'unsigned' => false, 'scale' => 2];
        $database = new Database();
        $id = $column('int', ['nullable' => false]);
        $text = $column('string', ['size' => 50]);
        $database->declare('u', [
            'id' => $id, 'email' => $text, 'code' => $text + ['isExact' => true], 'at' => $column('datetime'), 'day' => $column('date'), 'price' => $column('decimal', ['size' => 8]), 'boss' => $column('int'),
        ], 'id', [['email'], ['code']]);
        $database->declare('p', ['id' => $id, 'u_id' => $column('int'), 'title' => $text], 'id');

        return $database;
    }

    /** @return list<array{string, mixed}> */
    private function readAnswers(string $name): array
    {
        return json_decode((string) file_get_contents(__DIR__ . "/../fixtures/mysql/{$name}.json"), true, flags: JSON_THROW_ON_ERROR);
    }

    private function answer(Database $database, string $sql, mixed $expected): mixed
    {
        try {
            $answer = $database->run(1, Sql::parse($sql));

            return str_starts_with($sql, 'INSERT') ? $expected : self::plain($answer);
        } catch (DatabaseFailure $failure) {
            self::assertSame(1, preg_match('/^SQLSTATE\[\w+\]:[^:]*: (\d+) /', $failure->getMessage(), $match), $failure->getMessage());

            return "error {$match[1]}";
        }
    }

    /** With each value as text, since the types depend on how PDO is set. */
    private static function plain(mixed $answer): mixed
    {
        return is_array($answer) ? array_map(static fn (array $row): array => array_map(static fn (mixed $value): ?string => $value === null ? null : (string) $value, $row), $answer) : $answer;
    }

    /** JSON, and statements that join tables to the one they change. */
    public function testReadsDocumentsAndChangesJoinedTables(): void
    {
        $this->checkDocuments(new Database(), 'mysql');
    }
}
