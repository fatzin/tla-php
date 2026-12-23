<?php

namespace Scenarios;

use PDO;
use PDOException;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

// Each check ran with PDO and MySQL 8.4 too, and expects what they answered.

abstract class Check
{
    public function setUp(): void
    {
        Model::table('items', ['name' => 'string', 'qty' => 'int', 'price' => '?decimal', 'ratio' => '?float', 'flag' => 'bool', 'note' => '?string', 'born' => '?date', 'at' => '?datetime'], [['name']]);
        Model::table('logs', ['msg' => 'string']);
    }

    protected function pdo(array $options = []): PDO
    {
        $config = require __DIR__ . '/../config/db.php';

        return new PDO($config['dsn'], $config['user'], $config['password'], $options + [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    }

    protected function add(PDO $pdo, string $name, int $qty = 1): void
    {
        $pdo->prepare('INSERT INTO items (name, qty, flag) VALUES (?, ?, 0)')->execute([$name, $qty]);
    }

    protected function info(\Throwable $e): array
    {
        return $e instanceof PDOException ? [$e->errorInfo[0] ?? null, $e->errorInfo[1] ?? null] : [null, null];
    }

    protected function same(mixed $expected, mixed $actual, string $what): void
    {
        if ($expected !== $actual) {
            throw new \Error("{$what}: " . var_export($expected, true) . ' expected, got ' . var_export($actual, true));
        }
    }

    protected function throws(string $class, \Closure $do, string $what): \Throwable
    {
        try {
            $do();
        } catch (\Throwable $error) {
            $this->same(true, $error instanceof $class, $what . ' (' . $error::class . ': ' . $error->getMessage() . ')');

            return $error;
        }
        throw new \Error("{$what}: nothing was thrown");
    }
}

#[Scenario]
final class Pdo01_LastinsertidBeforeAnyInsert extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $this->same('0', $pdo->lastInsertId(), 'before an insert');
        $pdo->query('SELECT 1');
        $this->same('0', $pdo->lastInsertId(), 'after a select');
    }
}

#[Scenario]
final class Pdo02_LastinsertidAfterWrites extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $this->add($pdo, 'a');
        $this->same('1', $pdo->lastInsertId(), 'after an insert');
        $pdo->exec("INSERT INTO items (name, qty, flag) VALUES ('b', 1, 0), ('c', 1, 0)");
        $this->same('2', $pdo->lastInsertId(), 'after a multi-row insert: the first id');
        $pdo->exec("UPDATE items SET qty = 5 WHERE name = 'a'");
        $this->same('0', $pdo->lastInsertId(), 'after an update');
        $pdo->exec("INSERT INTO items (id, name, qty, flag) VALUES (10, 'd', 1, 0)");
        $this->same('10', $pdo->lastInsertId(), 'after an insert with an id');
        try {
            $pdo->exec("INSERT INTO items (name, qty, flag) VALUES ('a', 1, 0)");
        } catch (PDOException) {
        }
        $this->same('10', $pdo->lastInsertId(), 'after a failed insert');
        $this->add($pdo, 'e');
        $this->same('12', $pdo->lastInsertId(), 'the sequence goes on after an explicit id; the failed insert used 11');
    }
}

#[Scenario]
final class Pdo03_LastinsertidPerConnectionAndTypes extends Check
{
    #[Process]
    public function run(): void
    {
        $one = $this->pdo();
        $two = $this->pdo();
        $this->add($one, 'a');
        $this->add($two, 'b');
        $this->same(['1', '2', 'string'], [$one->lastInsertId(), $two->lastInsertId(), gettype($one->lastInsertId())], 'each connection has its own');
    }
}

#[Scenario]
final class Pdo04_RowcountOfWrites extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $this->add($pdo, 'a');
        $this->add($pdo, 'b');
        $this->add($pdo, 'c');
        $update = $pdo->prepare('UPDATE items SET qty = :q WHERE name = :n');
        $update->execute(['q' => 5, 'n' => 'a']);
        $this->same(1, $update->rowCount(), 'update of one row');
        $update->execute(['q' => 5, 'n' => 'a']);
        $this->same(0, $update->rowCount(), 'update to the same value');
        $update->execute(['q' => 5, 'n' => 'zz']);
        $this->same(0, $update->rowCount(), 'update of no row');
        $all = $pdo->prepare('UPDATE items SET qty = 5');
        $all->execute();
        $this->same(2, $all->rowCount(), 'update of three rows, one of which has 5 already');
        $this->same(3, $pdo->exec('DELETE FROM items'), 'exec returns the rows deleted');
        $this->same(0, $pdo->exec('DELETE FROM items'), 'delete of nothing');
    }
}

#[Scenario]
final class Pdo05B_RowcountOnDuplicateKeyUpdate extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $pdo->exec("INSERT INTO items (name, qty, flag) VALUES ('a', 1, 0)");
        $this->same(2, $pdo->exec("INSERT INTO items (name, qty, flag) VALUES ('a', 9, 0) ON DUPLICATE KEY UPDATE qty = 9"), 'on duplicate key update: changed');
        $this->same(0, $pdo->exec("INSERT INTO items (name, qty, flag) VALUES ('a', 9, 0) ON DUPLICATE KEY UPDATE qty = 9"), 'on duplicate key update: not changed');
        $this->same(1, $pdo->exec("INSERT INTO items (name, qty, flag) VALUES ('z', 9, 0) ON DUPLICATE KEY UPDATE qty = 9"), 'on duplicate key update: inserted');
    }
}

#[Scenario]
final class Pdo05C_OnDuplicateKeyUpdateValuesFunction extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $pdo->exec("INSERT INTO items (name, qty, flag) VALUES ('a', 1, 0)");
        $this->same(2, $pdo->exec("INSERT INTO items (name, qty, flag) VALUES ('a', 9, 0) ON DUPLICATE KEY UPDATE qty = VALUES(qty)"), 'VALUES() in the update part');
    }
}

#[Scenario]
final class Pdo06_RowcountOfSelect extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $this->add($pdo, 'a');
        $this->add($pdo, 'b');
        $statement = $pdo->query('SELECT * FROM items');
        $this->same(2, $statement->rowCount(), 'rows of a select');
        $statement->fetch();
        $this->same(2, $statement->rowCount(), 'after a fetch');
    }
}

#[Scenario]
final class Pdo07A_TypesOfARow extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $pdo->prepare('INSERT INTO items (name, qty, price, ratio, flag, note, born, at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute(['x', 3, '2.50', 1.5, 1, null, '2026-03-04', '2026-03-04 05:06:07']);
        $row = $pdo->query('SELECT * FROM items')->fetch();
        $this->same(['id' => 1, 'name' => 'x', 'qty' => 3, 'price' => '2.50', 'ratio' => 1.5, 'flag' => 1, 'note' => null, 'born' => '2026-03-04', 'at' => '2026-03-04 05:06:07'], $row, 'FETCH_ASSOC with the default (emulated) prepares');
    }
}

#[Scenario]
final class Pdo07B_TypesOfAggregates extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $pdo->prepare('INSERT INTO items (name, qty, price, ratio, flag) VALUES (?, ?, ?, ?, ?)')->execute(['x', 3, '2.50', 1.5, 1]);
        $row = $pdo->query('SELECT COUNT(*) AS c, SUM(qty) AS s, AVG(qty) AS a, MAX(qty) AS mx, MIN(price) AS mn, SUM(ratio) AS sr FROM items')->fetch();
        $this->same(['c' => 1, 's' => '3', 'a' => '3.0000', 'mx' => 3, 'mn' => '2.50', 'sr' => 1.5], $row, 'aggregates');
    }
}

#[Scenario]
final class Pdo07D_DivisionGivesADecimal extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $row = $pdo->query('SELECT 1/2 AS e, 10/5 AS h')->fetch();
        $this->same(['e' => '0.5000', 'h' => '2.0000'], $row, 'division');
    }
}

#[Scenario]
final class Pdo08A_TypesWithNativePrepares extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo([PDO::ATTR_EMULATE_PREPARES => false]);
        $this->add($pdo, 'x', 3);
        $statement = $pdo->prepare('SELECT id, qty, price, flag FROM items WHERE id = ?');
        $statement->execute([1]);
        $this->same(['id' => 1, 'qty' => 3, 'price' => null, 'flag' => 0], $statement->fetch(), 'native prepares');
    }
}

#[Scenario]
final class Pdo08B_StringifyFetches extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo([PDO::ATTR_STRINGIFY_FETCHES => true]);
        $this->add($pdo, 'x', 3);
        $this->same(['id' => '1', 'qty' => '3'], $pdo->query('SELECT id, qty FROM items')->fetch(), 'stringify');
    }
}

#[Scenario]
final class Pdo09_FetchModes extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $this->add($pdo, 'a', 5);
        $this->add($pdo, 'b', 6);
        $this->same([1, 'a'], array_values($pdo->query('SELECT id, name FROM items')->fetch(PDO::FETCH_NUM)), 'FETCH_NUM');
        $this->same(['id' => 1, 0 => 1, 'name' => 'a', 1 => 'a'], $pdo->query('SELECT id, name FROM items')->fetch(PDO::FETCH_BOTH), 'FETCH_BOTH: the keys alternate');
        $this->same([['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']], $pdo->query('SELECT id, name FROM items')->fetchAll(), 'fetchAll');
        $this->same(['a', 'b'], $pdo->query('SELECT name, id FROM items')->fetchAll(PDO::FETCH_COLUMN), 'FETCH_COLUMN');
        $this->same([1, 2], $pdo->query('SELECT name, id FROM items')->fetchAll(PDO::FETCH_COLUMN, 1), 'FETCH_COLUMN of the second');
        $this->same(['a' => 5, 'b' => 6], $pdo->query('SELECT name, qty FROM items')->fetchAll(PDO::FETCH_KEY_PAIR), 'FETCH_KEY_PAIR');
        $row = $pdo->query('SELECT id, name FROM items')->fetch(PDO::FETCH_OBJ);
        $this->same(['stdClass', 1, 'a'], [$row::class, $row->id, $row->name], 'FETCH_OBJ');
        $row = $pdo->query('SELECT id, name FROM items')->fetchObject();
        $this->same(['stdClass', 'a'], [$row::class, $row->name], 'fetchObject');
        $this->same([[], false, false, false], [$pdo->query('SELECT * FROM items WHERE id = 99')->fetchAll(), $pdo->query('SELECT * FROM items WHERE id = 99')->fetch(), $pdo->query('SELECT * FROM items WHERE id = 99')->fetchColumn(), $pdo->query('SELECT id FROM items WHERE id = 99')->fetch(PDO::FETCH_COLUMN)], 'nothing');
        $statement = $pdo->query('SELECT id, name FROM items');
        $this->same([1, 'b', false, false], [$statement->fetchColumn(), $statement->fetchColumn(1), $statement->fetchColumn(), $statement->fetchColumn()], 'fetchColumn takes a whole row each time');
    }
}

#[Scenario]
final class Pdo10_DefaultFetchModeIsBoth extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = new PDO(...array_values(['dsn' => (require __DIR__ . '/../config/db.php')['dsn'], 'user' => (require __DIR__ . '/../config/db.php')['user'], 'password' => '']));
        $this->add($pdo, 'a');
        $this->same(['id' => 1, 0 => 1, 'name' => 'a', 1 => 'a'], $pdo->query('SELECT id, name FROM items')->fetch(), 'no options at all: FETCH_BOTH');
        $this->throws(PDOException::class, fn () => $pdo->query('SELECT nothing FROM items'), 'errors throw without the option (PHP 8)');
    }
}

#[Scenario]
final class Pdo11_IteratingAndReexecuting extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $this->add($pdo, 'a');
        $this->add($pdo, 'b');
        $names = [];
        foreach ($pdo->query('SELECT name FROM items') as $row) {
            $names[] = $row['name'];
        }
        $this->same(['a', 'b'], $names, 'foreach over a statement');
        $statement = $pdo->prepare('SELECT name FROM items WHERE id = ?');
        $statement->execute([1]);
        $first = $statement->fetch();
        $statement->execute([2]);
        $this->same(['a', 'b', false], [$first['name'], $statement->fetch()['name'], $statement->fetch()], 'execute again');
        $statement = $pdo->query('SELECT name FROM items');
        $statement->fetch();
        $this->same([['name' => 'b']], $statement->fetchAll(), 'fetchAll after a fetch gives the rest');
    }
}

#[Scenario]
final class Pdo12_LimitWithExecuteArray extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $this->add($pdo, 'a');
        $this->add($pdo, 'b');
        $statement = $pdo->prepare('SELECT name FROM items ORDER BY id LIMIT ?');
        $e = $this->throws(PDOException::class, fn () => $statement->execute([1]), 'execute([1]) quotes the number: LIMIT \'1\'');
        $this->same(['42000', 1064], [$e->errorInfo[0] ?? null, $e->errorInfo[1] ?? null], 'syntax error');
        $statement->bindValue(1, 1, PDO::PARAM_INT);
        $statement->execute();
        $this->same([['name' => 'a']], $statement->fetchAll(), 'bindValue with PARAM_INT');
        $native = $this->pdo([PDO::ATTR_EMULATE_PREPARES => false]);
        $statement = $native->prepare('SELECT name FROM items ORDER BY id LIMIT ?');
        $statement->execute([2]);
        $this->same(2, count($statement->fetchAll()), 'native prepares take the number');
    }
}

#[Scenario]
final class Pdo13_BooleansInExecuteArray extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $this->throws(PDOException::class, fn () => $pdo->prepare('INSERT INTO items (name, qty, flag) VALUES (?, ?, ?)')->execute(['a', 1, false]), 'false is bound as the empty string');
        $pdo->prepare('INSERT INTO items (name, qty, flag) VALUES (?, ?, ?)')->execute(['b', 1, true]);
        $statement = $pdo->prepare('INSERT INTO items (name, qty, flag) VALUES (:n, 1, :f)');
        $statement->bindValue(':n', 'c');
        $statement->bindValue(':f', false, PDO::PARAM_BOOL);
        $statement->execute();
        $this->same([['name' => 'b', 'flag' => 1], ['name' => 'c', 'flag' => 0]], $pdo->query('SELECT name, flag FROM items ORDER BY id')->fetchAll(), 'rows');
    }
}

#[Scenario]
final class Pdo14A_TooFewParameters extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $e = $this->throws(PDOException::class, fn () => $pdo->prepare('SELECT * FROM items WHERE id = ? AND qty = ?')->execute([1]), 'too few');
        $this->same(['HY093', 'SQLSTATE[HY093]: Invalid parameter number: number of bound variables does not match number of tokens'], [$e->errorInfo[0] ?? null, $e->getMessage()], 'too few: code and text');
    }
}

#[Scenario]
final class Pdo14B_TooManyParameters extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $this->throws(PDOException::class, fn () => $pdo->prepare('SELECT * FROM items WHERE id = ?')->execute([1, 2]), 'too many');
    }
}

#[Scenario]
final class Pdo14C_WrongParameterName extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $e = $this->throws(PDOException::class, fn () => $pdo->prepare('SELECT * FROM items WHERE id = :id')->execute(['other' => 1]), 'wrong name');
        $this->same('HY093', $e->errorInfo[0] ?? null, 'wrong name: code');
        $this->same(true, $pdo->prepare('SELECT * FROM items WHERE id = :id')->execute([':id' => 1]), 'a colon in the key is allowed');
    }
}

#[Scenario]
final class Pdo14D_NamedAndPositional extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $this->throws(PDOException::class, fn () => $pdo->prepare('SELECT * FROM items WHERE id = :id AND qty = ?')->execute(['id' => 1, 1]), 'named and positional');
    }
}

#[Scenario]
final class Pdo15_SameNamedParameterTwice extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $this->add($pdo, 'a', 7);
        $sql = 'SELECT name FROM items WHERE name = :v OR qty = :v';
        $statement = $pdo->prepare($sql);
        $statement->execute(['v' => 7]);
        $this->same([['name' => 'a']], $statement->fetchAll(), 'emulated prepares allow it');
        $native = $this->pdo([PDO::ATTR_EMULATE_PREPARES => false]);
        $this->throws(PDOException::class, fn () => $native->prepare($sql)->execute(['v' => 7]), 'native prepares do not');
    }
}

#[Scenario]
final class Pdo16A_UniqueViolation extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $this->add($pdo, 'a');
        $e = $this->throws(PDOException::class, fn () => $this->add($pdo, 'a'), 'unique');
        $this->same(['23000', ['23000', 1062]], [$e->getCode(), $this->info($e)], 'unique: codes');
        $this->same("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'a' for key 'items.items_name_unique'", $e->getMessage(), 'unique: message');
    }
}

#[Scenario]
final class Pdo16C_UnknownTableAndColumn extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $e = $this->throws(PDOException::class, fn () => $pdo->query('SELECT * FROM nothing'), 'unknown table');
        $this->same(['42S02', 1146], $this->info($e), 'unknown table: codes');
        $e = $this->throws(PDOException::class, fn () => $pdo->query('SELECT nothing FROM items'), 'unknown column');
        $this->same(['42S22', 1054, "SQLSTATE[42S22]: Column not found: 1054 Unknown column 'nothing' in 'field list'"], [...$this->info($e), $e->getMessage()], 'unknown column');
    }
}

#[Scenario]
final class Pdo16D_NotNullAndNoDefault extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $e = $this->throws(PDOException::class, fn () => $pdo->exec("INSERT INTO items (name, qty, flag) VALUES (NULL, 1, 0)"), 'null');
        $this->same(['23000', 1048, "SQLSTATE[23000]: Integrity constraint violation: 1048 Column 'name' cannot be null"], [...$this->info($e), $e->getMessage()], 'null');
        $e = $this->throws(PDOException::class, fn () => $pdo->exec("INSERT INTO items (name, qty) VALUES ('q', 1)"), 'no default');
        $this->same(['HY000', 1364], $this->info($e), 'field without a default value');
    }
}

#[Scenario]
final class Pdo16E_UnknownColumnInOtherPlaces extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $this->add($pdo, 'a');
        $this->throws(PDOException::class, fn () => $pdo->query('SELECT `nothing` FROM items'), 'quoted name in the select list');
        $this->throws(PDOException::class, fn () => $pdo->query('SELECT nothing FROM items WHERE id = 1'), 'bare name in the select list');
        $this->throws(PDOException::class, fn () => $pdo->query('SELECT id FROM items WHERE nothing = 1'), 'in where');
        $this->throws(PDOException::class, fn () => $pdo->query('SELECT id FROM items ORDER BY nothing'), 'in order by');
        $this->throws(PDOException::class, fn () => $pdo->exec('UPDATE items SET nothing = 1'), 'in the set of an update');
        $this->throws(PDOException::class, fn () => $pdo->exec('UPDATE items SET qty = 1 WHERE nothing = 1'), 'in the where of an update');
        $this->throws(PDOException::class, fn () => $pdo->exec("INSERT INTO items (name, nothing) VALUES ('b', 1)"), 'in an insert');
        $this->throws(PDOException::class, fn () => $pdo->query('SELECT id FROM items GROUP BY nothing'), 'in group by');
        $this->throws(PDOException::class, fn () => $pdo->query('SELECT COUNT(nothing) FROM items'), 'in an aggregate');
    }
}

#[Scenario]
final class Pdo16F_UnknownColumnWithoutRows extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $this->throws(PDOException::class, fn () => $pdo->query('SELECT nothing FROM items'), 'select on an empty table');
        $this->throws(PDOException::class, fn () => $pdo->query('SELECT id FROM items WHERE nothing = 1'), 'where on an empty table');
        $this->throws(PDOException::class, fn () => $pdo->exec('UPDATE items SET nothing = 1'), 'update of an empty table');
        $this->throws(PDOException::class, fn () => $pdo->exec('UPDATE items SET qty = 1 WHERE nothing = 1'), 'update where on an empty table');
        $this->add($pdo, 'a');
        $this->throws(PDOException::class, fn () => $pdo->query('SELECT nothing FROM items WHERE id = 99'), 'select where no row matches');
        $this->throws(PDOException::class, fn () => $pdo->query('SELECT id FROM items WHERE id = 99 AND nothing = 1'), 'unknown column after a condition that is false');
    }
}

#[Scenario]
final class Pdo17A_StringTooLong extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $e = $this->throws(PDOException::class, fn () => $pdo->exec("INSERT INTO items (name, qty, flag) VALUES ('" . str_repeat('x', 256) . "', 1, 0)"), 'too long');
        $this->same(['22001', 1406], $this->info($e), 'data too long');
    }
}

#[Scenario]
final class Pdo17B_NumberOutOfRange extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $e = $this->throws(PDOException::class, fn () => $pdo->exec("INSERT INTO items (name, qty, flag) VALUES ('a', 3000000000, 0)"), 'out of range');
        $this->same(['22003', 1264], $this->info($e), 'out of range');
    }
}

#[Scenario]
final class Pdo17C_TextIntoInteger extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $e = $this->throws(PDOException::class, fn () => $pdo->exec("INSERT INTO items (name, qty, flag) VALUES ('a', 'abc', 0)"), 'not a number');
        $this->same(['HY000', 1366], $this->info($e), 'incorrect integer');
    }
}

#[Scenario]
final class Pdo17D_ImpossibleDateAndDecimalRounding extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $e = $this->throws(PDOException::class, fn () => $pdo->exec("INSERT INTO items (name, qty, flag, born) VALUES ('a', 1, 0, '2026-02-30')"), 'impossible date');
        $this->same(['22007', 1292], $this->info($e), 'incorrect date');
        $this->same(1, $pdo->exec("INSERT INTO items (name, qty, flag, price) VALUES ('b', 1, 0, 1.005)"), 'insert');
        $this->same('1.01', $pdo->query("SELECT price FROM items WHERE name = 'b'")->fetchColumn(), 'rounded half up');
    }
}

#[Scenario]
final class Pdo18_TransactionStateErrors extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $this->same([false, true, true], [$pdo->inTransaction(), $pdo->beginTransaction(), $pdo->inTransaction()], 'begin');
        $e = $this->throws(PDOException::class, fn () => $pdo->beginTransaction(), 'nested begin');
        $this->same('There is already an active transaction', $e->getMessage(), 'nested begin: message');
        $this->same([true, false], [$pdo->commit(), $pdo->inTransaction()], 'commit');
        $e = $this->throws(PDOException::class, fn () => $pdo->commit(), 'commit without a transaction');
        $this->same('There is no active transaction', $e->getMessage(), 'commit: message');
        $e = $this->throws(PDOException::class, fn () => $pdo->rollBack(), 'rollback without a transaction');
        $this->same('There is no active transaction', $e->getMessage(), 'rollback: message');
        $this->same(true, $e->getCode() === 0 && $e->errorInfo === null, 'code and errorInfo of these');
    }
}

#[Scenario]
final class Pdo20_ErrorInTransactionDoesNotAbortIt extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        $this->add($pdo, 'a');
        $this->throws(PDOException::class, fn () => $this->add($pdo, 'a'), 'duplicate');
        $this->same(true, $pdo->inTransaction(), 'still in a transaction');
        $this->add($pdo, 'b');
        $pdo->commit();
        $this->same(['a', 'b'], $pdo->query('SELECT name FROM items ORDER BY id')->fetchAll(PDO::FETCH_COLUMN), 'what was committed');
    }
}

#[Scenario]
final class Pdo23_DoubleQuotedStringsAreText extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $this->add($pdo, 'a', 1);
        $this->same(1, $pdo->exec('UPDATE items SET qty = qty + 1 WHERE name = "a"'), 'a double-quoted string is a string in MySQL');
        $this->same([['qty' => 2]], $pdo->query('SELECT qty FROM items WHERE name = "a"')->fetchAll(), 'in a select');
    }
}

#[Scenario]
final class Pdo25_Quote extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $this->same(["'plain'", "'a\\'b'", "'a\\\\b'", "'a\\nb'", "''", "'é'", "'a\\\"b'"], [$pdo->quote('plain'), $pdo->quote("a'b"), $pdo->quote('a\\b'), $pdo->quote("a\nb"), $pdo->quote(''), $pdo->quote('é'), $pdo->quote('a"b')], 'quote');
    }
}

#[Scenario]
final class Pdo26_NullComparisons extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $this->add($pdo, 'a');
        $statement = $pdo->prepare('SELECT COUNT(*) FROM items WHERE note = ?');
        $statement->execute([null]);
        $this->same(0, (int) $statement->fetchColumn(), 'note = NULL matches nothing');
        $this->same(1, (int) $pdo->query('SELECT COUNT(*) FROM items WHERE note IS NULL')->fetchColumn(), 'IS NULL');
        $statement = $pdo->prepare('SELECT COUNT(*) FROM items WHERE note <=> ?');
        $statement->execute([null]);
        $this->same(1, (int) $statement->fetchColumn(), '<=> NULL');
        $this->same(null, $pdo->query('SELECT note FROM items')->fetchColumn(), 'a NULL column');
        $this->same(false, $pdo->query('SELECT note FROM items WHERE id = 5')->fetchColumn(), 'no row is not NULL');
    }
}

#[Scenario]
final class Pdo28A_GuardedDecrement extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $this->add($pdo, 'a', 1);
        $take = $pdo->prepare('UPDATE items SET qty = qty - 1 WHERE name = ? AND qty > 0');
        $take->execute(['a']);
        $first = $take->rowCount();
        $take->execute(['a']);
        $this->same([1, 0, 0], [$first, $take->rowCount(), (int) $pdo->query('SELECT qty FROM items')->fetchColumn()], 'a guarded decrement');
    }
}

#[Scenario]
final class Pdo28B_AssignmentsRunFromLeftToRight extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $this->add($pdo, 'a', 1);
        $this->same(1, $pdo->exec("UPDATE items SET qty = qty * 2, ratio = qty / 4 WHERE name = 'a'"), 'two assignments');
        $this->same([2, 0.5], [(int) $pdo->query('SELECT qty FROM items')->fetchColumn(), (float) $pdo->query('SELECT ratio FROM items')->fetchColumn()], 'MySQL assigns from left to right: ratio uses the new qty');
    }
}

#[Scenario]
final class Pdo29A_OrderLimitIn extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $this->add($pdo, 'a');
        $this->add($pdo, 'copy');
        $this->same([['name' => 'a'], ['name' => 'copy']], $pdo->query('SELECT name FROM items ORDER BY name')->fetchAll(), 'order by');
        $this->same([['name' => 'copy']], $pdo->query('SELECT name FROM items ORDER BY name DESC LIMIT 1 OFFSET 0')->fetchAll(), 'limit');
        $this->same(2, count($pdo->query('SELECT id FROM items WHERE id IN (1, 2)')->fetchAll()), 'in');
    }
}

#[Scenario]
final class Pdo30B_ErrorComesAtExecute extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $statement = $pdo->prepare('SELECT nothing FROM items');
        $this->same(true, $statement instanceof \PDOStatement, 'with emulated prepares prepare() does not fail');
        $this->throws(PDOException::class, fn () => $statement->execute(), 'execute fails');
    }
}

#[Scenario]
final class Pdo31A_StatementProperties extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $statement = $pdo->prepare('SELECT * FROM items WHERE id = ?');
        $this->same('SELECT * FROM items WHERE id = ?', $statement->queryString, 'queryString');
        $this->same(null, $statement->errorCode(), 'errorCode of a statement not executed');
    }
}

#[Scenario]
final class Pdo31C_GetAttribute extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $this->same(PDO::ERRMODE_EXCEPTION, $pdo->getAttribute(PDO::ATTR_ERRMODE), 'getAttribute');
    }
}

#[Scenario]
final class Pdo32_DecimalAndFloatValuesRoundtrip extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $pdo->prepare('INSERT INTO items (name, qty, price, ratio, flag) VALUES (?, ?, ?, ?, ?)')->execute(['a', 1, 0.1 + 0.2, 0.1 + 0.2, 0]);
        $row = $pdo->query('SELECT price, ratio FROM items')->fetch();
        $this->same(['0.30', 0.3], [$row['price'], $row['ratio']], 'a float into DECIMAL(10,2) and DOUBLE');
        $pdo->exec("UPDATE items SET price = price + 0.005");
        $this->same('0.31', $pdo->query('SELECT price FROM items')->fetchColumn(), 'decimal arithmetic is rounded back to the scale');
    }
}

#[Scenario]
final class Pdo33_DateAndTimeColumns extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $pdo->prepare('INSERT INTO items (name, qty, flag, born, at) VALUES (?, 1, 0, ?, ?)')->execute(['a', '2026-1-2', '2026-01-02T03:04:05']);
        $this->same(['2026-01-02', '2026-01-02 03:04:05'], array_values($pdo->query('SELECT born, at FROM items')->fetch()), 'loosely written dates are normalised');
        $e = $this->throws(PDOException::class, fn () => $pdo->exec("INSERT INTO items (name, qty, flag, at) VALUES ('b', 1, 0, '0000-00-00 00:00:00')"), 'zero date');
        $this->same(1292, $e->errorInfo[1] ?? null, 'zero date: code');
        $pdo->exec("INSERT INTO items (name, qty, flag, at) VALUES ('c', 1, 0, '2026-01-02 03:04:05.9')");
        $this->same('2026-01-02 03:04:06', $pdo->query("SELECT at FROM items WHERE name = 'c'")->fetchColumn(), 'fraction rounds');
    }
}

#[Scenario]
final class Pdo34_UniqueAcrossNullAndMultipleRows extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $pdo->exec("INSERT INTO items (name, qty, flag) VALUES ('a', 1, 0)");
        $e = $this->throws(PDOException::class, fn () => $pdo->exec("INSERT INTO items (name, qty, flag) VALUES ('b', 1, 0), ('a', 1, 0)"), 'a statement with a duplicate');
        $this->same(1, (int) $pdo->query('SELECT COUNT(*) FROM items')->fetchColumn(), 'the whole statement is undone');
    }
}

#[Scenario]
final class Pdo35_FailedInsertUsesASequenceNumber extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $this->add($pdo, 'a');
        $this->throws(PDOException::class, fn () => $this->add($pdo, 'a'), 'duplicate');
        $this->add($pdo, 'b');
        $this->same('3', $pdo->lastInsertId(), 'a failed insert consumed id 2');
    }
}

#[Scenario]
final class Pdo22_TransactionLeftOpenIsRolledBack extends Check
{
    #[Process]
    public function run(): void
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        $this->add($pdo, 'a');
    }

    #[AtEnd]
    public function nothingWasAdded(): bool
    {
        return Model::rows('items') === [];
    }
}
