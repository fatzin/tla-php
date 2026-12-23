<?php

declare(strict_types=1);

/*
 * Compares the database of scenarios with a real MySQL: random statements of two processes,
 * one at a time, on both. Every answer, every wait, every deadlock and all rows are compared.
 *
 *   MYSQL_DSN='mysql:host=127.0.0.1;dbname=empty' MYSQL_USER=root MYSQL_PASSWORD= \
 *       php scripts/compare-with-mysql.php [--count=1000] [--seed=1] [--isolation='read committed'] [--indexed=1] [--found=0] [--show=1] [--record=150]
 *
 * --indexed=0 also looks rows up without an index, where MySQL locks every row it reads.
 * --found=1 connects with MYSQL_ATTR_FOUND_ROWS, so that an UPDATE counts what it found.
 * --show=N prints N schedules of each kind of difference. --record=N writes N schedules of each
 * isolation level, with the answers of MySQL, to tests/fixtures/mysql/schedules.json for the tests.
 *
 * Needs the extension pcntl and an empty database: it creates and drops the tables a and b.
 * Exits with 1 when an answer is different. Two things are only counted: MySQL waits where the model
 * does not, since it locks more than the rows of a statement; and a statement that waited may miss a
 * row that was added meanwhile, since MySQL goes on from where it stopped.
 */

use TlaPhp\Tests\Php\SimulatedSchedule;

// A process may have nothing to do for longer than the usual minute.
ini_set('default_socket_timeout', '-1');

require __DIR__ . '/../vendor/autoload.php';

$options = ['count' => 1000, 'seed' => 1, 'isolation' => '', 'indexed' => 1, 'show' => 1, 'record' => 0, 'found' => 0];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--(\w+)=(.+)$/', $argument, $match) === 1 && isset($options[$match[1]])) {
        $options[$match[1]] = is_numeric($match[2]) ? (int) $match[2] : $match[2];
    }
}

function connect(): PDO
{
    global $options;
    return new PDO((string) getenv('MYSQL_DSN'), getenv('MYSQL_USER') ?: 'root', getenv('MYSQL_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, (class_exists('Pdo\Mysql') ? Pdo\Mysql::ATTR_FOUND_ROWS : PDO::MYSQL_ATTR_FOUND_ROWS) => $options['found'] !== 0]);
}

/** Two connections, each in a process of its own so that one can wait while the other goes on. */
final class RealSchedule
{
    /** @var array<int, resource> */
    private array $sockets = [];
    /** @var array<int, int> */
    private array $children = [];
    /** @var array<int, int> how many answers are to come, by process */
    private array $expected = [];
    private PDO $database;

    public function __construct()
    {
        foreach ([1, 2] as $process) {
            [$ours, $theirs] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $child = pcntl_fork();
            if ($child === 0) {
                fclose($ours);
                self::serve($theirs);
            }
            fclose($theirs);
            $this->sockets[$process] = $ours;
            $this->children[$process] = $child;
        }
        $this->database = connect();
        $others = array_diff($this->database->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), array_keys(SimulatedSchedule::TABLES));
        if ($others !== []) {
            $this->stop();
            fwrite(STDERR, "The database is not empty: it has the table {$others[array_key_first($others)]}\n");
            exit(2);
        }
        $this->database->exec('DROP TABLE IF EXISTS b, a');
        foreach (SimulatedSchedule::TABLES as $table => $columns) {
            $this->database->exec("CREATE TABLE {$table} ({$columns}) ENGINE=InnoDB");
        }
    }

    /** @param resource $socket */
    private static function serve($socket): never
    {
        $database = connect();
        while (($line = fgets($socket)) !== false) {
            $sql = json_decode($line);
            try {
                if (str_starts_with($sql, 'SELECT')) {
                    $answer = ['ok', $database->query($sql)->fetchAll()];
                } else {
                    $count = $database->exec($sql);
                    $answer = ['ok', preg_match('/^(INSERT|UPDATE|DELETE)/', $sql) === 1 ? $count : null];
                }
            } catch (PDOException $error) {
                $answer = ['fail', $error->errorInfo[1] ?? $error->getMessage()];
            }
            fwrite($socket, json_encode($answer) . "\n");
        }
        // Without destructors: they would close what belongs to the parent.
        posix_kill((int) getmypid(), SIGKILL);
        exit;
    }

    /** @param list<string> $setup */
    public function start(string $isolation, array $setup): void
    {
        foreach ([1, 2] as $process) {
            $this->send($process, 'ROLLBACK');
        }
        while ($this->expected !== []) {
            $this->settle();
        }
        $this->database->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (array_keys(SimulatedSchedule::TABLES) as $table) {
            $this->database->exec("TRUNCATE {$table}");
        }
        $this->database->exec('SET FOREIGN_KEY_CHECKS = 1');
        array_map($this->database->exec(...), $setup);
        foreach ([1, 2] as $process) {
            $this->run($process, "SET SESSION TRANSACTION ISOLATION LEVEL {$isolation}");
        }
    }

    /** @return list<mixed> */
    public function run(int $process, string $sql): array
    {
        $this->send($process, $sql);
        do {
            $answer = $this->receive($process) ?? ($this->isAnyoneWaiting() ? $this->receive($process) ?? ['wait'] : null);
        } while ($answer === null);
        return $answer;
    }

    /** @return array<int, list<mixed>> */
    public function settle(): array
    {
        $answers = [];
        foreach (array_keys($this->expected) as $process) {
            do {
                $answer = $this->receive($process);
            } while ($answer === null && !$this->isAnyoneWaiting());
            $answer ??= $this->receive($process);
            if ($answer !== null) {
                $answers[$process] = $answer;
            }
        }
        return $answers;
    }

    /** @return array<string, list<array<string, mixed>>> */
    public function getRows(): array
    {
        return array_map(fn (string $table) => $this->database->query("SELECT * FROM {$table} ORDER BY id")->fetchAll(), ['a' => 'a', 'b' => 'b']);
    }

    public function stop(): void
    {
        foreach ($this->children as $child) {
            posix_kill($child, SIGKILL);
            pcntl_waitpid($child, $status);
        }
    }

    private function send(int $process, string $sql): void
    {
        fwrite($this->sockets[$process], json_encode($sql) . "\n");
        $this->expected[$process] = ($this->expected[$process] ?? 0) + 1;
    }

    /** @return list<mixed>|null */
    private function receive(int $process): ?array
    {
        $read = [$this->sockets[$process]];
        $write = $except = null;
        if (stream_select($read, $write, $except, 0, 3000) !== 1) {
            return null;
        }
        if (--$this->expected[$process] === 0) {
            unset($this->expected[$process]);
        }
        $line = fgets($this->sockets[$process]);
        if ($line === false) {
            throw new RuntimeException("The connection of process {$process} ended");
        }
        return json_decode($line, true);
    }

    private function isAnyoneWaiting(): bool
    {
        return (int) $this->database->query('SELECT COUNT(*) FROM performance_schema.data_lock_waits w JOIN performance_schema.data_locks l ON l.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID WHERE l.OBJECT_SCHEMA = DATABASE()')->fetchColumn() > 0;
    }
}

/** Random statements about the tables a and b. */
final class StatementGenerator
{
    public function __construct(private bool $isIndexed)
    {
    }

    /** @return list<string> */
    public function makeSetup(): array
    {
        $setup = $used = [];
        for ($i = 1, $count = mt_rand(0, 4); $i <= $count; $i++) {
            $unique = $this->value();
            $unique = isset($used[$unique]) ? 'NULL' : $unique;
            $used[$unique] = true;
            $setup[] = "INSERT INTO a (u, v, s) VALUES ({$unique}, " . mt_rand(0, 3) . ", '" . $this->pick(['x', 'y']) . "')";
            if (mt_rand(0, 2) === 0) {
                $setup[] = "INSERT INTO b (a_id, n) VALUES ({$i}, 1)";
            }
        }
        return $setup;
    }

    public function make(): string
    {
        $id = mt_rand(1, 4);
        $row = fn () => mt_rand(1, 7) . ", {$this->value()}";
        return $this->pick([
            fn () => "SELECT * FROM a WHERE {$this->where()} ORDER BY id",
            fn () => 'SELECT * FROM a ORDER BY id',
            fn () => 'SELECT * FROM b ORDER BY id',
            fn () => "SELECT COUNT(*) AS c, SUM(v) AS t, MAX(u) AS m FROM a WHERE {$this->where()}",
            fn () => "SELECT * FROM a WHERE {$this->where()} ORDER BY id FOR UPDATE",
            fn () => "SELECT * FROM a WHERE id = {$id} FOR UPDATE",
            fn () => "SELECT * FROM a WHERE {$this->where()} ORDER BY id LOCK IN SHARE MODE",
            fn () => "UPDATE a SET v = v + 1 WHERE {$this->where()}",
            fn () => "UPDATE a SET v = v + 1 WHERE id = {$id}",
            fn () => "UPDATE a SET v = v - 1 WHERE id = {$id} AND v > 0",
            fn () => "UPDATE a SET u = {$this->value()} WHERE id = {$id}",
            fn () => "UPDATE a SET s = 'y', v = " . mt_rand(0, 3) . " WHERE {$this->where()}",
            fn () => "UPDATE a SET v = NULL WHERE id = {$id}",
            fn () => "DELETE FROM a WHERE {$this->where()}",
            fn () => "DELETE FROM b WHERE a_id = {$id}",
            fn () => "INSERT INTO a (id, u, v) VALUES ({$row()}, " . mt_rand(0, 3) . ')',
            fn () => "INSERT INTO a (id, u, v) VALUES ({$row()}, 1), ({$row()}, 2)",
            fn () => "INSERT INTO a (id, u, v) VALUES ({$row()}, NULL)",
            fn () => "INSERT IGNORE INTO a (id, u, v) VALUES ({$row()}, 9)",
            fn () => "INSERT INTO a (id, u, v) VALUES ({$row()}, 1) ON DUPLICATE KEY UPDATE v = v + 1",
            fn () => "INSERT INTO a (id, u, v) VALUES ({$row()}, 1), ({$row()}, 2) ON DUPLICATE KEY UPDATE v = 1",
            fn () => 'INSERT INTO b (id, a_id, n) VALUES (' . mt_rand(1, 7) . ", {$id}, {$this->value()})",
            ...($this->isIndexed ? [] : [fn () => 'SELECT a.id, COUNT(b.id) AS c FROM a LEFT JOIN b ON b.a_id = a.id GROUP BY a.id ORDER BY a.id']),
        ])();
    }

    public function pick(array $of): mixed
    {
        return $of[mt_rand(0, count($of) - 1)];
    }

    private function value(): string
    {
        return $this->pick(['1', '2', '3', '4', '5', 'NULL']);
    }

    private function where(): string
    {
        $indexed = ['id = ' . mt_rand(1, 5), 'id = ' . mt_rand(1, 5), 'u = ' . mt_rand(1, 4), 'id = ' . mt_rand(1, 4) . ' AND v >= ' . mt_rand(0, 2), 'id = 99'];
        $others = ['v = ' . mt_rand(0, 3), 'v > ' . mt_rand(0, 3), 'id IN (' . mt_rand(1, 2) . ', ' . mt_rand(3, 4) . ')', 'u IS NULL', "s = 'x'", 'NOT (v = 1)', 'u IS NOT NULL AND v < 2', 'id = 1 OR u = 3'];
        return $this->pick($this->isIndexed ? $indexed : [...$indexed, ...$others]);
    }
}

$real = new RealSchedule();
$generator = new StatementGenerator($options['indexed'] !== 0);
$isolations = $options['isolation'] === '' ? ['read committed', 'repeatable read', 'serializable'] : [$options['isolation']];
$verdicts = $recorded = $shown = [];
$isDifferent = false;

for ($number = 0; $number < $options['count']; $number++) {
    mt_srand($options['seed'] * 100000 + $number);
    $isolation = $isolations[$number % count($isolations)];
    $setup = $generator->makeSetup();
    $real->start($isolation, $setup);
    $simulated = new SimulatedSchedule($isolation, $options['found'] !== 0);
    foreach ($setup as $sql) {
        $simulated->run(0, $sql);
    }
    $steps = [];
    $log = $setup;
    $isOpen = $waiting = [1 => false, 2 => false];
    $savepoints = [1 => 0, 2 => 0];
    $verdict = 'equal';
    for ($step = 0; $step < 14 && $verdict === 'equal'; $step++) {
        $process = $waiting[1] ? 2 : ($waiting[2] ? 1 : mt_rand(1, 2));
        if (!$isOpen[$process]) {
            $sql = mt_rand(0, 4) > 0 ? 'BEGIN' : $generator->make();
            $savepoints[$process] = 0;
        } else {
            $end = $savepoints[$process] > 0 ? $generator->pick(['COMMIT', 'ROLLBACK', "ROLLBACK TO s{$savepoints[$process]}"]) : $generator->pick(['COMMIT', 'COMMIT', 'ROLLBACK', 'SAVEPOINT s1']);
            $sql = mt_rand(0, 4) > 0 ? $generator->make() : $end;
            $savepoints[$process] = str_contains($sql, ' s1') ? (int) str_starts_with($sql, 'SAVEPOINT') : $savepoints[$process];
        }
        $isOpen[$process] = $sql === 'BEGIN' || ($isOpen[$process] && $sql !== 'COMMIT' && $sql !== 'ROLLBACK');
        $answers = [$real->run($process, $sql), $simulated->run($process, $sql)];
        array_push($log, "P{$process} {$sql}", '     MySQL ' . json_encode($answers[0]), '     model ' . json_encode($answers[1]));
        $wasWaiting = in_array(true, $waiting, true);
        $settled = [[], []];
        if ($answers[0] === ['fail', 1213] || ($wasWaiting && $answers[1] === ['wait'])) {
            // Two that wait for each other. MySQL may end either of them.
            $isReal = $answers[0] === ['fail', 1213] || in_array(['fail', 1213], $real->settle(), true);
            $isModel = $wasWaiting && $answers[1] === ['wait'];
            $verdict = $isReal && $isModel ? 'equal, a deadlock' : ($isReal ? 'a deadlock only in MySQL' : 'a deadlock only in the model');
            break;
        }
        if ($wasWaiting && $answers[0][0] !== 'wait') {
            $settled = [$real->settle(), $simulated->settle()];
            array_push($log, '     goes on, MySQL ' . json_encode($settled[0]), '     goes on, model ' . json_encode($settled[1]));
        }
        $kind = (string) strtok($sql, ' ');
        if ($answers[0] === ['wait'] || $answers[1] === ['wait']) {
            $verdict = $answers[0] === $answers[1] ? 'equal' : ($answers[0] === ['wait'] ? 'waits only in MySQL' : 'waits only in the model') . ": {$kind}";
            $waiting[$process] = true;
        } elseif (SimulatedSchedule::normalize($answers[0]) !== SimulatedSchedule::normalize($answers[1])) {
            $verdict = "DIFFERENT answer: {$kind}";
        } elseif (array_keys($settled[0]) !== array_keys($settled[1])) {
            $verdict = in_array(['fail', 1213], $settled[0], true) ? 'a deadlock only in MySQL' : (count($settled[0]) > count($settled[1]) ? 'waits longer in the model' : 'waits longer in MySQL');
        } elseif (SimulatedSchedule::normalize($settled[0]) !== SimulatedSchedule::normalize($settled[1])) {
            $verdict = in_array(['fail', 1213], $settled[0], true) ? 'a deadlock only in MySQL' : 'another answer after waiting';
        } else {
            $waiting = $settled[0] === [] ? $waiting : [1 => false, 2 => false];
            $rows = $real->getRows();
            if (SimulatedSchedule::normalize($rows) !== SimulatedSchedule::normalize($simulated->getRows())) {
                array_push($log, '     MySQL ' . json_encode($rows), '     model ' . json_encode($simulated->getRows()));
                $verdict = "DIFFERENT rows after {$kind}";
            }
        }
        $steps[] = [$process, $sql, $answers[0], (object) $settled[0]];
    }
    $verdicts[$verdict] = ($verdicts[$verdict] ?? 0) + 1;
    $isDifferent = $isDifferent || str_contains($verdict, 'DIFFERENT');
    if (!str_starts_with($verdict, 'equal') && ($shown[$verdict] ?? 0) < $options['show']) {
        $shown[$verdict] = ($shown[$verdict] ?? 0) + 1;
        echo "Schedule {$number}, {$isolation}: {$verdict}\n", implode("\n", $log), "\n\n";
    }
    if ($verdict === 'equal' && count($recorded[$isolation] ?? []) < $options['record']) {
        $recorded[$isolation][] = ['setup' => $setup, 'steps' => $steps, 'rows' => $real->getRows()];
    }
}
$real->stop();
arsort($verdicts);
foreach ($verdicts as $verdict => $count) {
    printf("%7d  %s\n", $count, $verdict);
}
if ($options['record'] > 0) {
    file_put_contents(__DIR__ . '/../tests/fixtures/mysql/schedules.json', json_encode($recorded, JSON_THROW_ON_ERROR) . "\n");
}
exit($isDifferent ? 1 : 0);
