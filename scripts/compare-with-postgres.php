<?php

declare(strict_types=1);

/*
 * Compares the database of scenarios with a real PostgreSQL: random statements of two processes,
 * one at a time, on both. Every answer, every wait, every deadlock and all rows are compared.
 *
 *   POSTGRES_DSN='pgsql:host=127.0.0.1;dbname=empty;user=postgres' \
 *       php scripts/compare-with-postgres.php [--count=1000] [--seed=1] [--isolation='read committed'] [--show=1] [--record=150]
 *
 * --show=N prints N schedules of each kind of difference. --record=N writes N schedules of each
 * isolation level, with the answers of PostgreSQL, to tests/fixtures/postgres/schedules.json for the tests.
 * A deadlock is found sooner with deadlock_timeout=100ms on the server.
 *
 * Needs the extension pcntl and an empty database: it creates and drops the tables a, b and c.
 * Exits with 1 when an answer is different. In serializable, a transaction may fail in one of them only:
 * PostgreSQL decides by the pages it read, and the model by the rows, so that is counted and is no difference.
 */

use TlaPhp\Tests\Php\SimulatedSchedule;

// A process may have nothing to do for longer than the usual minute.
ini_set('default_socket_timeout', '-1');

require __DIR__ . '/../vendor/autoload.php';

$options = ['count' => 1000, 'seed' => 1, 'isolation' => '', 'show' => 1, 'record' => 0];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--(\w+)=(.+)$/', $argument, $match) === 1 && isset($options[$match[1]])) {
        $options[$match[1]] = is_numeric($match[2]) ? (int) $match[2] : $match[2];
    }
}

function connect(): PDO
{
    return new PDO((string) getenv('POSTGRES_DSN'), getenv('POSTGRES_USER') ?: null, getenv('POSTGRES_PASSWORD') ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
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
        $others = array_diff($this->database->query("SELECT tablename FROM pg_tables WHERE schemaname = 'public'")->fetchAll(PDO::FETCH_COLUMN), array_keys(SimulatedSchedule::POSTGRES_TABLES));
        if ($others !== []) {
            $this->stop();
            fwrite(STDERR, "The database is not empty: it has the table {$others[array_key_first($others)]}\n");
            exit(2);
        }
        $this->database->exec('DROP TABLE IF EXISTS c, b, a');
        foreach (SimulatedSchedule::POSTGRES_TABLES as $table => $columns) {
            $this->database->exec("CREATE TABLE {$table} ({$columns})");
        }
    }

    /** @param resource $socket */
    private static function serve($socket): never
    {
        $database = connect();
        while (($line = fgets($socket)) !== false) {
            $sql = json_decode($line);
            try {
                if (str_starts_with($sql, 'SELECT') || str_contains($sql, 'RETURNING')) {
                    $answer = ['ok', $database->query($sql)->fetchAll()];
                } else {
                    $count = $database->exec($sql);
                    $answer = ['ok', preg_match('/^(INSERT|UPDATE|DELETE)/', $sql) === 1 ? $count : null];
                }
            } catch (PDOException $error) {
                $answer = ['fail', $error->errorInfo[0] ?? $error->getMessage()];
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
        $this->database->exec('TRUNCATE a, b, c RESTART IDENTITY');
        array_map($this->database->exec(...), $setup);
        foreach ([1, 2] as $process) {
            $this->run($process, "SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL {$isolation}");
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
        return array_map(fn (string $table) => $this->database->query("SELECT * FROM {$table} ORDER BY id")->fetchAll(), ['a' => 'a', 'b' => 'b', 'c' => 'c']);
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
        return (int) $this->database->query("SELECT COUNT(*) FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock'")->fetchColumn() > 0;
    }
}

/** Random statements about the tables a, b and c. */
final class StatementGenerator
{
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
            if (mt_rand(0, 2) === 0) {
                $setup[] = "INSERT INTO c (a_id, n) VALUES ({$i}, 1)";
            }
        }
        return $setup;
    }

    public function make(): string
    {
        $id = mt_rand(1, 4);
        $row = fn () => mt_rand(1, 7) . ", {$this->value()}";
        $lock = $this->pick(['UPDATE', 'UPDATE', 'NO KEY UPDATE', 'SHARE', 'KEY SHARE']) . $this->pick(['', '', ' SKIP LOCKED', ' NOWAIT']);
        return $this->pick([
            fn () => "SELECT * FROM a WHERE {$this->where()} ORDER BY id",
            fn () => 'SELECT * FROM a ORDER BY id',
            fn () => 'SELECT * FROM b ORDER BY id',
            fn () => 'SELECT * FROM a ORDER BY u, id',
            fn () => "SELECT COUNT(*) AS c, SUM(v) AS t, MAX(u) AS m, AVG(v) AS g FROM a WHERE {$this->where()}",
            fn () => "SELECT id, v / 2 AS h, v > 1 AS o FROM a WHERE {$this->where()} ORDER BY id DESC",
            fn () => "SELECT * FROM a WHERE {$this->where()} ORDER BY id FOR {$lock}",
            fn () => "SELECT * FROM a WHERE id = {$id} FOR {$lock}",
            fn () => "SELECT * FROM a WHERE {$this->where()} ORDER BY id LIMIT " . mt_rand(1, 2) . " FOR {$lock}",
            fn () => "SELECT a.id, a.v, b.n FROM a JOIN b ON b.a_id = a.id WHERE a.{$this->where()} ORDER BY a.id, b.id FOR {$lock}",
            fn () => "SELECT a.id, b.n FROM a LEFT JOIN b ON b.a_id = a.id WHERE a.id = {$id} ORDER BY b.id FOR UPDATE OF a",
            fn () => 'SELECT SUM(v) FROM a FOR UPDATE',
            fn () => "SELECT id, (SELECT SUM(v) FROM a) AS t FROM a WHERE id = {$id} FOR UPDATE",
            fn () => "UPDATE a SET v = v + 1 WHERE {$this->where()}",
            fn () => "UPDATE a SET v = v + 1 WHERE id = {$id}",
            fn () => "UPDATE a SET v = v WHERE id = {$id}",
            fn () => "UPDATE a SET v = v - 1 WHERE id = {$id} AND v > 0",
            fn () => "UPDATE a SET v = v - 1 WHERE id = {$id} AND v > 0 RETURNING id, v",
            fn () => "UPDATE a SET v = (SELECT COUNT(*) FROM b) WHERE id = {$id}",
            fn () => "UPDATE a SET v = v + 1 WHERE id = (SELECT id FROM a WHERE v < 2 ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED)",
            fn () => "UPDATE a SET u = {$this->value()} WHERE id = {$id}",
            fn () => "UPDATE a SET v = v + 5, u = v WHERE id = {$id}",
            fn () => "UPDATE a SET s = 'y', v = " . mt_rand(0, 3) . " WHERE {$this->where()}",
            fn () => "UPDATE a SET v = NULL WHERE id = {$id}",
            fn () => "UPDATE b SET a_id = {$id} WHERE id = " . mt_rand(1, 3),
            fn () => "DELETE FROM a WHERE {$this->where()}",
            fn () => "DELETE FROM b WHERE a_id = {$id}",
            fn () => "DELETE FROM c WHERE a_id = {$id}",
            fn () => "INSERT INTO a (u, v) VALUES ({$this->value()}, 1)",
            fn () => "INSERT INTO a (u, v) VALUES ({$this->value()}, 1) RETURNING id",
            fn () => "INSERT INTO a (id, u, v) VALUES ({$row()}, " . mt_rand(0, 3) . ')',
            fn () => "INSERT INTO a (id, u, v) VALUES ({$row()}, 1), ({$row()}, 2)",
            fn () => "INSERT INTO a (id, u, v) VALUES ({$row()}, NULL)",
            fn () => "INSERT INTO a (id, u, v) VALUES ({$row()}, 9) ON CONFLICT DO NOTHING",
            fn () => "INSERT INTO a (id, u, v) VALUES ({$row()}, 9) ON CONFLICT (id) DO NOTHING",
            fn () => "INSERT INTO a (id, u, v) VALUES ({$row()}, 1) ON CONFLICT (id) DO UPDATE SET v = a.v + excluded.v",
            fn () => "INSERT INTO a (u, v) VALUES ({$this->value()}, 1) ON CONFLICT (u) DO UPDATE SET v = a.v + 1",
            fn () => "INSERT INTO a (id, u, v) VALUES ({$row()}, 1), ({$row()}, 2) ON CONFLICT (id) DO UPDATE SET v = 1",
            fn () => 'INSERT INTO b (id, a_id, n) VALUES (' . mt_rand(1, 7) . ", {$id}, {$this->value()})",
            fn () => "INSERT INTO b (a_id, n) SELECT id, v FROM a WHERE {$this->where()} ORDER BY id",
            fn () => "INSERT INTO c (a_id, n) VALUES ({$id}, 1)",
            fn () => 'SELECT pg_advisory_xact_lock(' . mt_rand(1, 2) . ')',
            fn () => 'SELECT pg_try_advisory_xact_lock(' . mt_rand(1, 2) . ') AS t',
            fn () => 'SELECT a.id, COUNT(b.id) AS c FROM a LEFT JOIN b ON b.a_id = a.id GROUP BY a.id ORDER BY a.id',
            fn () => 'SELECT 1 / (v - v) AS z FROM a',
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
        return $this->pick(['id = ' . mt_rand(1, 5), 'id = ' . mt_rand(1, 5), 'u = ' . mt_rand(1, 4), 'id = ' . mt_rand(1, 4) . ' AND v >= ' . mt_rand(0, 2), 'id = 99', 'v = ' . mt_rand(0, 3), 'v > ' . mt_rand(0, 3), 'id IN (' . mt_rand(1, 2) . ', ' . mt_rand(3, 4) . ')', 'u IS NULL', "s = 'x'", 'id > 0']);
    }
}

$real = new RealSchedule();
$generator = new StatementGenerator();
$isolations = $options['isolation'] === '' ? ['read committed', 'repeatable read', 'serializable'] : [$options['isolation']];
$verdicts = $recorded = $shown = [];
$isDifferent = false;

for ($number = 0; $number < $options['count']; $number++) {
    mt_srand($options['seed'] * 100000 + $number);
    $isolation = $isolations[$number % count($isolations)];
    $setup = $generator->makeSetup();
    $real->start($isolation, $setup);
    $simulated = new SimulatedSchedule($isolation, isPostgres: true);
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
        }
        $isOpen[$process] = $sql === 'BEGIN' || ($isOpen[$process] && $sql !== 'COMMIT' && $sql !== 'ROLLBACK');
        $answers = [$real->run($process, $sql), $simulated->run($process, $sql)];
        array_push($log, "P{$process} {$sql}", '     PostgreSQL ' . json_encode($answers[0]), '     model ' . json_encode($answers[1]));
        $wasWaiting = in_array(true, $waiting, true);
        if (str_contains($sql, ' s1') && $answers[0][0] === 'ok') {
            // One that failed left none, and one that was gone back to is still there; the frameworks use it once.
            $savepoints[$process] = (int) str_starts_with($sql, 'SAVEPOINT');
        }
        $settled = [[], []];
        if ($answers[0] === ['fail', '40P01'] || ($wasWaiting && $answers[1] === ['wait'])) {
            // Two that wait for each other. PostgreSQL may end either of them.
            $isReal = $answers[0] === ['fail', '40P01'] || in_array(['fail', '40P01'], $real->settle(), true);
            // PostgreSQL looks for one only after deadlock_timeout.
            for ($i = 0; $i < 60 && !$isReal && $answers[0] === ['wait'] && $answers[1] === ['wait']; $i++) {
                usleep(20_000);
                $isReal = in_array(['fail', '40P01'], $real->settle(), true);
            }
            $isModel = $wasWaiting && $answers[1] === ['wait'];
            $verdict = $isReal && $isModel ? 'equal, a deadlock' : ($isReal ? 'a deadlock only in PostgreSQL' : 'a deadlock only in the model');
            break;
        }
        if ($wasWaiting && $answers[0][0] !== 'wait') {
            $settled = [$real->settle(), $simulated->settle()];
            array_push($log, '     goes on, PostgreSQL ' . json_encode($settled[0]), '     goes on, model ' . json_encode($settled[1]));
        }
        $kind = (string) strtok($sql, ' ');
        if ($answers[0] === ['wait'] || $answers[1] === ['wait']) {
            $verdict = $answers[0] === $answers[1] ? 'equal' : ($answers[0] === ['wait'] ? 'waits only in PostgreSQL' : 'waits only in the model') . ": {$kind}";
            $waiting[$process] = true;
        } elseif (SimulatedSchedule::normalize($answers[0]) !== SimulatedSchedule::normalize($answers[1])) {
            $isSerial = $isolation === 'serializable' && in_array(['fail', '40001'], $answers, true);
            $verdict = $isSerial ? 'fails to serialize only in ' . ($answers[0] === ['fail', '40001'] ? 'PostgreSQL' : 'the model') : "DIFFERENT answer: {$kind}";
        } elseif (array_keys($settled[0]) !== array_keys($settled[1])) {
            $verdict = in_array(['fail', '40P01'], $settled[0], true) ? 'a deadlock only in PostgreSQL' : (count($settled[0]) > count($settled[1]) ? 'waits longer in the model' : 'waits longer in PostgreSQL');
        } elseif (SimulatedSchedule::normalize($settled[0]) !== SimulatedSchedule::normalize($settled[1])) {
            $verdict = in_array(['fail', '40P01'], $settled[0], true) ? 'a deadlock only in PostgreSQL' : ($isolation === 'serializable' && (in_array(['fail', '40001'], $settled[0], true) || in_array(['fail', '40001'], $settled[1], true)) ? 'fails to serialize only in one of them' : 'DIFFERENT answer after waiting');
        } else {
            $waiting = $settled[0] === [] ? $waiting : [1 => false, 2 => false];
            $rows = $real->getRows();
            if (SimulatedSchedule::normalize($rows) !== SimulatedSchedule::normalize($simulated->getRows())) {
                array_push($log, '     PostgreSQL ' . json_encode($rows), '     model ' . json_encode($simulated->getRows()));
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
    file_put_contents(__DIR__ . '/../tests/fixtures/postgres/schedules.json', json_encode($recorded, JSON_THROW_ON_ERROR) . "\n");
}
exit($isDifferent ? 1 : 0);
