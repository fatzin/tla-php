<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\PhpSourceError;
use TlaPhp\Php\Run\World\Dialect;

/** Scenarios of applications that have PostgreSQL. */
final class PostgresScenarioTest extends TestCase
{
    use RunsScenarioCode;

    private const string ITEMS = "Model::table('items', ['name' => '?string(20)', 'stock' => 'int', 'on_sale' => '?bool', 'price' => '?decimal(8,2)'], [['name']]);";

    /** Each step of fixtures/postgres/pdo.php gives what PDO gave with a real PostgreSQL 16. */
    public function testPdoAnswersAsWithPostgres(): void
    {
        $steps = str_replace(["<?php\n", "declare(strict_types=1);\n", "namespace TlaPhpAnswers;\n"], '', (string) file_get_contents(__DIR__ . '/../fixtures/postgres/pdo.php'));
        $report = $this->runCode("#[Scenario] class S { public function setUp(): void { " . self::ITEMS . ' }
            #[Process] public function p(): void {
                $db = new \PDO("pgsql:host=db;dbname=app", "me", "secret");
                foreach (steps() as $name => $step) {
                    try { $answer = $step($db); } catch (\PDOException $e) { $answer = [$e->getCode(), $e->getMessage(), $e->errorInfo]; }
                    Model::record("answers", [$name => $answer]);
                }
                throw new \LogicException("answers " . json_encode(Model::recorded("answers"), JSON_PRESERVE_ZERO_FRACTION));
            } }', before: $steps);
        self::assertSame(1, preg_match('/answers (\[.*\])/', $report->toText(), $match), $report->toText());
        $answers = array_merge(...json_decode($match[1], true, flags: JSON_THROW_ON_ERROR));
        $expected = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/postgres/pdo.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(array_keys($expected), array_keys($answers));
        foreach ($expected as $name => $answer) {
            // Where in the statement it is wrong, and the rest of the row, are left out.
            $all = [$answer];
            array_walk_recursive($all, static function (mixed &$value): void {
                $value = is_string($value) ? preg_replace('/\n(?:LINE \d|CONTEXT|DETAIL:  Failing row).*$/s', '', $value) : $value;
            });
            self::assertSame($all[0], $answers[$name], $name);
        }
    }

    /** What a real MySQL 8.4 was seen to do: the isolation is for the next transaction, and a statement alone that looks at a table is one. */
    public function testTheIsolationOfTheNextTransactionIsForThatOneOnly(): void
    {
        $code = '#[Scenario(isolation: "read committed")] class S { public function setUp(): void { ' . self::ITEMS . ' Model::insert("items", ["name" => "a", "stock" => 1]); }
            #[Process] public function write(\PDO $db): void { $db->exec("UPDATE items SET stock = stock + 1"); }
            #[Process] public function read(\PDO $db): void {
                $db->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ"); BETWEEN
                $db->beginTransaction();
                $read = fn () => $db->query("SELECT stock FROM items WHERE id = 1")->fetchColumn();
                Model::record("same", $read() === $read());
                $db->commit();
            }
            #[AtEnd] public function same(): bool { return Model::recorded("same") === [true]; } }';
        $kept = ['', '$db->query("SELECT 1")->fetchAll();', '$db->exec("SET NAMES utf8mb4");', '$db->exec("SET TRANSACTION ISOLATION LEVEL READ COMMITTED"); $db->exec("set transaction isolation level repeatable read");', '$db->exec("SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ"); $db->query("SELECT * FROM items")->fetchAll();'];
        $gone = ['$db->query("SELECT * FROM items")->fetchAll();', '$db->exec("UPDATE items SET stock = 5 WHERE id = 9");', '$db->beginTransaction(); $db->commit();', '$db->exec("BEGIN"); $db->exec("ROLLBACK");', '$db->exec("COMMIT");', '$db->exec("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");', '$db->exec("SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED");'];
        foreach ([[0, $kept], [12, $gone]] as [$exitCode, $statements]) {
            foreach ($statements as $between) {
                $report = $this->runCode(str_replace('BETWEEN', $between, $code));
                self::assertSame($exitCode, $report->exitCode, $between . $report->toText());
            }
        }
        $report = $this->runCode('#[Scenario] class S { #[Process] public function p(\PDO $db): void {
            $db->beginTransaction();
            try { $db->exec("SET TRANSACTION ISOLATION LEVEL READ COMMITTED"); } catch (\PDOException $e) { Model::record("error", $e->getMessage()); }
            $db->commit();
        } #[AtEnd] public function ok(): bool { return Model::recorded("error") === ["SQLSTATE[25001]: Active sql transaction: 1568 Transaction characteristics can\'t be changed while a transaction is in progress"]; } }');
        self::assertSame(0, $report->exitCode, $report->toText());
    }

    /** In PostgreSQL it is for the transaction that is open, before its first statement. */
    public function testTheIsolationOfTheOpenTransactionIsSetBeforeEverythingElse(): void
    {
        $code = '#[Scenario(database: "postgres")] class S { public function setUp(): void { ' . self::ITEMS . ' Model::insert("items", ["name" => "a", "stock" => 1]); }
            #[Process] public function write(\PDO $db): void { $db->exec("UPDATE items SET stock = stock + 1"); }
            #[Process] public function read(\PDO $db): void {
                BEFORE
                $db->beginTransaction(); INSIDE
                $read = fn () => $db->query("SELECT stock FROM items WHERE id = 1")->fetchColumn();
                Model::record("same", $read() === $read());
                $db->commit();
            }
            #[AtEnd] public function same(): bool { return Model::recorded("same") === [true]; } }';
        $set = '$db->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");';
        self::assertSame(0, $this->runCode(strtr($code, ['BEFORE' => '', 'INSIDE' => $set]))->exitCode);
        $report = $this->runCode(strtr($code, ['BEFORE' => $set, 'INSIDE' => '']));
        self::assertSame(12, $report->exitCode);
        self::assertStringContainsString('SET TRANSACTION ISOLATION LEVEL was sent without a transaction: PostgreSQL only warns', $report->toText());
        self::assertSame(12, $this->runCode(strtr($code, ['BEFORE' => '$db->beginTransaction();' . $set . '$db->commit();', 'INSIDE' => '']))->exitCode);
        foreach (['$db->query("SELECT 1")->fetchAll();' => 'must be called before any query', '$db->exec("SAVEPOINT a");' => 'must not be called in a subtransaction'] as $first => $message) {
            $report = $this->runCode(strtr($code, ['BEFORE' => '', 'INSIDE' => $first . $set]));
            self::assertStringContainsString("SQLSTATE[25001]: Active sql transaction: 7 ERROR:  SET TRANSACTION ISOLATION LEVEL {$message}", $report->toText());
        }
    }

    /** As the session handler of Symfony writes it. */
    public function testSetsSeveralColumnsAtOnce(): void
    {
        $code = '#[Scenario(database: "postgres")] class S { public function setUp(): void { ' . self::ITEMS . ' Model::insert("items", ["name" => "a", "stock" => 1]); }
            #[Process] public function p(\PDO $db): void {
                try { $db->exec("SQL"); } catch (\PDOException $e) { Model::record("error", explode("\n", $e->getMessage())[0]); }
            }
            #[AtEnd] public function shows(): bool { throw new \LogicException(json_encode([[Model::rows("items")[0]["name"], Model::rows("items")[0]["stock"]], Model::recorded("error")])); } }';
        $given = 'INSERT INTO items (id, name, stock) VALUES (1, \'b\', 5) ON CONFLICT (id) DO UPDATE SET';
        $columns = 'source for a multiple-column UPDATE item must be a sub-SELECT or ROW() expression';
        foreach ([
            "{$given} (name, stock) = (EXCLUDED.name, EXCLUDED.stock + items.stock)" => '[["b",6],[]]',
            "{$given} (name) = ROW(excluded.name), stock = 9" => '[["b",9],[]]',
            "UPDATE items SET (name, stock) = ROW('c', stock + 1) WHERE id = 1" => '[["c",2],[]]',
            "UPDATE items SET (name, stock) = ('c')" => '[["a",1],["SQLSTATE[0A000]: Feature not supported: 7 ERROR:  ' . $columns . '"]]',
            "UPDATE items SET (name, stock) = ('c', 1, 2)" => '[["a",1],["SQLSTATE[42601]: Syntax error: 7 ERROR:  number of columns does not match number of values"]]',
        ] as $sql => $expected) {
            self::assertStringContainsString($expected, $this->runCode(str_replace('SQL', $sql, $code))->toText(), $sql);
        }
    }

    public function testOnlyOneTakesTheLastOne(): void
    {
        $code = '#[Scenario(database: "postgres")] class S { public function setUp(): void { ' . self::ITEMS . ' Model::insert("items", ["name" => "a", "stock" => 1]); }
            #[Process(times: 2)] public function buy(): void {
                $db = new \PDO("pgsql:host=db"); $db->beginTransaction();
                $stock = $db->query("SELECT stock FROM items WHERE id = 1 LOCK")->fetchColumn();
                if ($stock > 0) { $db->exec("UPDATE items SET stock = stock - 1 WHERE id = 1"); }
                $db->commit();
            }
            #[Invariant] public function neverBelowZero(): bool { return Model::rows("items")[0]["stock"] >= 0; } }';
        self::assertSame(12, $this->runCode(str_replace('LOCK', '', $code))->exitCode);
        self::assertSame(0, $this->runCode(str_replace('LOCK', 'FOR UPDATE', $code))->exitCode);
        self::assertSame(12, $this->runCode(str_replace('LOCK', 'FOR KEY SHARE', $code))->exitCode);
        // The second one fails, and nothing is lost.
        self::assertSame(0, $this->runCode(str_replace('LOCK', '', $code), ['isolation' => 'repeatable read'])->exitCode);
    }

    public function testADeadlockEndsOneOfThem(): void
    {
        $report = $this->runCode('#[Scenario(database: "postgres")] class S { public function setUp(): void { ' . self::ITEMS . ' Model::insert("items", ["name" => "a", "stock" => 1]); Model::insert("items", ["name" => "b", "stock" => 1]); }
            #[Process] public function one(): void { $this->move(1, 2); }
            #[Process] public function two(): void { $this->move(2, 1); }
            private function move(int $from, int $to): void {
                $db = new \PDO("pgsql:host=db"); $db->beginTransaction();
                try {
                    $db->exec("UPDATE items SET stock = stock - 1 WHERE id = {$from}"); $db->exec("UPDATE items SET stock = stock + 1 WHERE id = {$to}");
                } catch (\PDOException $e) { Model::record("errors", $e->getMessage()); }
                $db->commit();
            }
            #[AtEnd] public function both(): bool { return Model::recorded("errors") === []; } }');
        self::assertSame(12, $report->exitCode);
        self::assertStringContainsString('SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected', $report->toText());
    }

    /** One that waits holds a snapshot of its own time, so what it does when it goes on does not surprise. */
    public function testAnAdvisoryLockWaitsAndTheRestReadsWhatIsNew(): void
    {
        $code = '#[Scenario(database: "postgres")] class S { public function setUp(): void { ' . self::ITEMS . ' }
            #[Process(times: 2)] public function number(): void {
                $db = new \PDO("pgsql:host=db"); $db->beginTransaction();
                LOCK
                $next = $db->query("SELECT COALESCE(MAX(stock), 0) + 1 FROM items")->fetchColumn();
                $db->exec("INSERT INTO items (stock) VALUES ({$next})");
                $db->commit();
            }
            #[AtEnd] public function each(): bool { return array_column(Model::rows("items"), "stock") === [1, 2]; } }';
        self::assertSame(12, $this->runCode(str_replace('LOCK', '', $code))->exitCode);
        self::assertSame(0, $this->runCode(str_replace('LOCK', '$db->query("SELECT pg_advisory_xact_lock(7)");', $code))->exitCode);
        // Together, the number is read with what was there before the wait.
        self::assertSame(12, $this->runCode(str_replace(['LOCK', 'SELECT COALESCE(MAX(stock), 0) + 1 FROM items'], ['', 'SELECT COALESCE(MAX(stock), 0) + 1 FROM items, (SELECT pg_advisory_xact_lock(7)) x'], $code))->exitCode);
    }

    public function testDoctrineOnPostgres(): void
    {
        $before = 'use Doctrine\ORM\Mapping as ORM; #[ORM\Entity] #[ORM\Table(name: "users")] class User { #[ORM\Id, ORM\GeneratedValue, ORM\Column] public ?int $id = null; #[ORM\Column(length: 50, unique: true)] public string $email = ""; #[ORM\Column] public bool $active = true; }';
        $report = $this->runCode('#[Scenario(database: "postgres")] class S {
            #[Process] public function p(\Doctrine\ORM\EntityManagerInterface $em): void {
                $user = new User(); $user->email = "a"; $em->persist($user); $em->flush();
                $c = $em->getConnection();
                Model::record("x", [$user->id, $c->lastInsertId(), $c->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform, $c->quoteIdentifier("a.b"), $c->fetchAllAssociative("SELECT * FROM users"), $c->fetchOne("INSERT INTO users (email, active) VALUES (?, ?) RETURNING id", ["b", "f"]), $c->lastInsertId()]);
                try { $c->executeStatement("INSERT INTO users (email, active) VALUES (\'a\', true)"); } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException $e) { Model::record("x", [$e->getCode(), $e->getSQLState()]); }
            }
            #[AtEnd] public function ok(): bool { return Model::recorded("x") === [[1, "1", true, "\"a\".\"b\"", [["id" => 1, "email" => "a", "active" => true]], 2, "2"], [7, "23505"]]; } }', before: $before);
        self::assertSame(0, $report->exitCode, $report->toText());
    }

    /** @return iterable<string, array{string, string, string, ?string}> */
    public static function provideConfigurations(): iterable
    {
        yield 'nothing' => ['README.md', 'postgres', 'mysql', null];
        yield 'Symfony' => ['.env', "# DATABASE_URL=\"mysql://a:b@127.0.0.1:3306/app\"\nDATABASE_URL=\"postgresql://a:b@127.0.0.1:5432/app?serverVersion=16&charset=utf8\"\n", 'postgres', '.env'];
        yield 'Laravel' => ['.env.example', "APP_NAME=x\nDB_CONNECTION=pgsql\n", 'postgres', '.env.example'];
        yield 'a new Laravel' => ['.env', "DB_CONNECTION=sqlite\n", 'mysql', null];
        yield 'config/database.php' => ['config/database.php', "<?php return ['default' => env('DB_CONNECTION', 'pgsql'), 'connections' => ['mysql' => ['driver' => 'mysql']]];", 'postgres', 'config/database.php'];
        yield 'Yii' => ['config/db.php', "<?php return ['class' => 'yii\\db\\Connection', 'dsn' => 'pgsql:host=localhost;dbname=x'];", 'postgres', 'config/db.php'];
        yield 'CodeIgniter' => ['app/Config/Database.php', "<?php class Database { public array \$default = ['DBDriver' => 'Postgre']; }", 'postgres', 'app/Config/Database.php'];
        yield 'CakePHP' => ['config/app.php', '<?php return ["Datasources" => ["default" => ["driver" => Cake\Database\Driver\Postgres::class]]];', 'postgres', 'config/app.php'];
        yield 'doctrine.yaml' => ['config/packages/doctrine.yaml', "doctrine:\n    dbal:\n        # driver: pdo_mysql\n        driver: 'pdo_pgsql'\n", 'postgres', 'config/packages/doctrine.yaml'];
        yield 'mysql' => ['.env', "DB_CONNECTION=mysql\n", 'mysql', '.env'];
    }

    #[DataProvider('provideConfigurations')]
    public function testFindsTheDatabaseOfTheProject(string $file, string $text, string $dialect, ?string $where): void
    {
        $this->addFile($file, $text);
        self::assertSame([$dialect, $where], Dialect::find($this->directory, "{$this->directory}/S.php"));
    }

    public function testSaysWhenTheConnectionIsToTheOtherDatabase(): void
    {
        $this->expectException(PhpSourceError::class);
        $this->expectExceptionMessage('This connection is to PostgreSQL, and the scenario runs on MySQL: use --database postgres');
        $this->runCode('#[Scenario(database: "mysql")] class S { #[Process] public function p() { new \PDO("pgsql:host=x"); } }');
    }

    /** The mapping of Doctrine says schemas, sequences with a name and a step, and unique indexes of a part of the rows. */
    public function testReadsWhatDoctrineSaysForPostgres(): void
    {
        $report = $this->runCode('#[Scenario(database: "postgres")] class S {
            public function setUp(): void { foreach ([1, 2] as $_) { \TlaPhp\Php\Rows::add(Ticket::class, ["code" => "a"]); } }
            #[Process(times: 2)] public function p(\Doctrine\ORM\EntityManagerInterface $em): void { $em->persist(new Ticket()); $em->persist(new Ticket()); $em->flush(); }
            #[AtEnd] public function all(): bool { return count(array_unique(array_column(Model::rows("ticket"), "id"))) === 6; }
        }', before: 'use Doctrine\ORM\Mapping as ORM;
            #[ORM\Entity, ORM\Table(name: "ticket", schema: "booking")] #[ORM\UniqueConstraint(name: "one_open", columns: ["code"], options: ["where" => "(gone = false)"])]
            class Ticket { #[ORM\Id, ORM\GeneratedValue(strategy: "SEQUENCE"), ORM\SequenceGenerator(sequenceName: "booking.numbers", allocationSize: 10), ORM\Column] public ?int $id = null; #[ORM\Column] public string $code = "a"; }');
        self::assertSame('ok', $report->status, $report->toText());
        self::assertStringContainsString('The unique index one_open of ticket is of a part of the rows', implode("\n", $report->notes));
    }

    /** The tables come from the mapping, so what somebody wrote into a migration by hand has to be said. */
    public function testSaysWhatOnlyAMigrationOfDoctrineHas(): void
    {
        $migration = static fn (string $up, string $down = '') => "<?php namespace DoctrineMigrations; final class V extends \\Doctrine\\Migrations\\AbstractMigration { public function up(\$schema): void { {$up} } public function down(\$schema): void { {$down} } }";
        $hash = strtoupper('uniq_' . dechex(crc32('Item')) . dechex(crc32('mail')));
        $this->addFile('migrations/Version1.php', $migration("\$this->addSql('CREATE UNIQUE INDEX {$hash} ON item (mail)'); \$this->addSql('CREATE UNIQUE INDEX gone ON item (code)'); \$this->addSql('CREATE UNIQUE INDEX by_hand ON shop.item (code) WHERE price > 0');", "\$this->addSql('DROP INDEX by_hand');"));
        $this->addFile('migrations/2026/Version2.php', $migration("\$this->addSql('DROP INDEX gone'); \$this->addSql('ALTER TABLE item ADD CONSTRAINT added UNIQUE (code)'); \$this->addSql('CREATE TRIGGER tr BEFORE UPDATE ON item FOR EACH ROW EXECUTE FUNCTION f()');"));
        $report = $this->runCode('#[Scenario(database: "postgres")] class S { #[Process] public function p(\Doctrine\ORM\EntityManagerInterface $em): void { $em->persist(new Item()); $em->flush(); } }', before: 'use Doctrine\ORM\Mapping as ORM;
            #[ORM\Entity] class Item { #[ORM\Id, ORM\GeneratedValue, ORM\Column] public ?int $id = null; #[ORM\Column] public string $code = "a"; #[ORM\Column(unique: true)] public string $mail = "a"; }');
        self::assertSame('ok', $report->status, $report->toText());
        $notes = implode("\n", $report->notes);
        self::assertStringContainsString('WARNING: the unique index by_hand of item is only in the migration Version1.php', $notes);
        self::assertStringContainsString('WARNING: the unique index added of item is only in the migration Version2.php', $notes);
        self::assertStringContainsString('The TRIGGER tr of the database is not modelled', $notes);
        self::assertSame(2, substr_count($notes, "is only in the migration"), $notes);
    }

    /** DB::unprepared() and the like send a text with many of them, and what comes after the first counts too. */
    public function testRunsEveryStatementOfOneText(): void
    {
        $report = $this->runCode('#[Scenario(database: "postgres")] class S {
            public function setUp(): void { $db = new \PDO("pgsql:host=db"); $db->exec("CREATE FUNCTION f() RETURNS trigger AS \$\$ BEGIN NEW.a = 1; RETURN NEW; END; \$\$ LANGUAGE plpgsql; DO \$\$ BEGIN PERFORM 1; END \$\$; CREATE TABLE a (id int, t text DEFAULT \'x;y\'); CREATE TABLE b (id int);"); }
            #[Process] public function p(): void { (new \PDO("pgsql:host=db"))->exec("INSERT INTO b (id) VALUES (1)"); }
            #[AtEnd] public function ok(): bool { return Model::rows("a") === [] && count(Model::rows("b")) === 1; } }');
        self::assertSame('ok', $report->status, $report->toText());
        self::assertStringContainsString('WARNING: a DO block of the database is not run', implode("\n", $report->notes));
        $report = $this->runCode('#[Scenario(database: "mysql")] class S {
            public function setUp(): void { $db = new \PDO("mysql:host=db"); $db->exec("CREATE TABLE a (id int); CREATE TRIGGER t BEFORE INSERT ON a FOR EACH ROW BEGIN IF NEW.id = 1 THEN SET NEW.id = 2; END IF; SET @x = 1; END; CREATE TABLE b (id int)"); }
            #[Process] public function p(): void { (new \PDO("mysql:host=db"))->exec("INSERT INTO b (id) VALUES (1)"); }
            #[AtEnd] public function ok(): bool { return Model::rows("a") === [] && count(Model::rows("b")) === 1; } }');
        self::assertSame('ok', $report->status, $report->toText());
        self::assertStringContainsString('The TRIGGER t of the database is not modelled', implode("\n", $report->notes));
    }
}
