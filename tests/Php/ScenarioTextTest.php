<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\PhpSourceError;

/** Text is the same whatever its case, as in MySQL; objects are destroyed when nothing refers to them; and what else each framework needed for that. */
final class ScenarioTextTest extends TestCase
{
    use RunsScenarioCode;

    private const string FAILS = 'private function fails(callable $f): string { try { $f(); return "ok"; } catch (\Throwable $e) { for (; $e->getPrevious(); $e = $e->getPrevious()); return preg_match("/\b(1062|1451|1452)\b/", $e->getMessage(), $m) === 1 ? $m[1] : $e::class . ": " . $e->getMessage(); } }';
    private const string YII2 = 'new \yii\web\Application(["components" => ["db" => ["dsn" => "mysql:host=db"]]]);';

    /** Runs one process, which records what it saw. */
    private function check(string $expected, string $code, string $setUp = '', string $before = ''): string
    {
        $report = $this->runCode('#[Scenario] class S { ' . self::FAILS . " public function setUp(): void { {$setUp} }
            #[Process] public function p(): void { {$code} }
            #[AtEnd] public function ok(): bool { \$seen = Model::recorded('seen'); \$seen === [{$expected}] or throw new \\RuntimeException('SEEN ' . json_encode(\$seen)); return true; } }", before: $before);
        self::assertSame('ok', $report->status, $report->toText());

        return $report->toText();
    }

    /** @return iterable<string, array{string, string, 2?: string, 3?: array<string, string>}> code that sets $add, code that makes the table, code to run before it, files */
    public static function provideCollations(): iterable
    {
        $laravel = '<?php use Illuminate\Support\Facades\Schema; return new class extends \Illuminate\Database\Migrations\Migration { public function up(): void { Schema::create("items", function ($t) { $t->id(); $t->string("name")->nullable()->unique(); $t->string("code")->nullable()->collation("utf8mb4_bin")->unique(); }); } };';
        yield 'Laravel' => ['$add = fn ($v) => \Illuminate\Support\Facades\DB::table("items")->insert($v);', '', '', ['database/migrations/2026_01_01_000000_items.php' => $laravel]];
        yield 'Yii 2' => ['$add = fn ($v) => \Yii::$app->db->createCommand()->insert("items", $v)->execute();', '(new class extends \yii\db\Migration { public function safeUp() { $this->createTable("items", ["id" => $this->primaryKey(), "name" => $this->string()->unique(), "code" => $this->string()->append("COLLATE utf8mb4_bin")->unique()]); } })->safeUp();', self::YII2];
        yield 'CakePHP' => ['$db = \Cake\Datasource\ConnectionManager::get("default"); $add = fn ($v) => $db->insert("items", $v);', '', '', ['config/Migrations/20240101000000_CreateItems.php' => '<?php class CreateItems extends \Migrations\AbstractMigration { public function change(): void { $this->table("items")->addColumn("name", "string", ["null" => true])->addColumn("code", "string", ["null" => true, "collation" => "utf8mb4_bin"])->addIndex(["name"], ["unique" => true])->addIndex(["code"], ["unique" => true])->create(); } }']];
        yield 'Model::table' => ['$db = new \PDO("mysql:host=db"); $add = fn ($v) => $db->prepare("INSERT INTO items (" . array_key_first($v) . ") VALUES (?)")->execute(array_values($v));', 'Model::table("items", ["name" => "?string", "code" => "?string collate utf8mb4_bin"], unique: [["name"], ["code"]]);'];
    }

    /** @param array<string, string> $files */
    #[DataProvider('provideCollations')]
    public function testAUniqueKeyIgnoresCaseUnlessItsColumnIsBinary(string $add, string $setUp, string $boot = '', array $files = []): void
    {
        foreach ($files as $path => $text) {
            $this->addFile($path, $text);
        }
        $text = $this->check("'ok', '1062', '1062', 'ok', 'ok', '1062'", "{$add} foreach ([['name' => 'José'], ['name' => 'JOSÉ'], ['name' => 'jose'], ['code' => 'a'], ['code' => 'A'], ['code' => 'a']] as \$v) { Model::record('seen', \$this->fails(fn () => \$add(\$v))); }", $boot . $setUp, before: '');
        self::assertStringContainsString("for the same text, as MySQL does by default", $text);
    }

    public function testDoctrineGivesTheCollationOfAColumn(): void
    {
        $this->addFile('composer.json', '{"require": {"doctrine/orm": "^3.0"}, "autoload": {"psr-4": {"App\\\\": "src/"}}}');
        $this->addFile('src/Entity/Item.php', <<<'PHP'
            <?php
            namespace App\Entity;
            use Doctrine\ORM\Mapping as ORM;
            #[ORM\Entity] class Item {
                #[ORM\Id, ORM\GeneratedValue, ORM\Column] public ?int $id = null;
                public function __construct(#[ORM\Column(unique: true)] public string $name, #[ORM\Column(unique: true, options: ['collation' => 'utf8mb4_bin'])] public string $code) {}
            }
            PHP);
        $this->check("'ok', '1062', 'ok', '1062'", '$db = \TlaPhp\Php\Container::get()->make(\Doctrine\ORM\EntityManagerInterface::class)->getConnection();
            foreach ([["a", "x"], ["A", "y"], ["b", "X"], ["c", "x"]] as [$name, $code]) { Model::record("seen", $this->fails(fn () => $db->insert("Item", ["name" => $name, "code" => $code]))); }');
    }

    public function testTwoPeopleWhoRegisterWithTheSameAddressInAnotherCase(): void
    {
        $code = '#[Scenario] class S { public function setUp(): void { Model::table("users", ["email" => "%s"], unique: [["email"]]); }
            private function register(string $email): void { $db = new \PDO("mysql:host=db"); $q = $db->prepare("SELECT id FROM users WHERE email = ?"); $q->execute([$email]); if ($q->fetch() === false) { $db->prepare("INSERT INTO users (email) VALUES (?)")->execute([$email]); } }
            #[Process] public function a(): void { $this->register("ana@x.com"); } #[Process] public function b(): void { $this->register("Ana@X.com"); }
            #[AtEnd] public function one(): bool { return count(Model::rows("users")) === 1; } }';
        self::assertStringContainsString('1062', $this->runCode(sprintf($code, 'string'))->toText());
        self::assertSame(12, $this->runCode(sprintf($code, 'string collate utf8mb4_bin'))->exitCode);
    }

    private const string GROUPS = 'Model::table("n", ["k" => "string", "v" => "int"]); foreach ([["a", 1], ["A", 2], ["b", 3]] as [$k, $v]) { Model::insert("n", ["k" => $k, "v" => $v]); }';

    /** @return iterable<string, array{string, string, 2?: string}> how many groups there are, by each framework */
    public static function provideGroups(): iterable
    {
        yield 'Laravel, which counts the first group' => ['$n = \Illuminate\Support\Facades\DB::table("n")->groupBy("k")->count();', '2'];
        yield 'Laravel, by pages' => ['$n = \Illuminate\Support\Facades\DB::table("n")->select("k")->groupBy("k")->paginate(1)->total();', '2'];
        yield 'Laravel, from a query' => ['$n = \Illuminate\Support\Facades\DB::query()->fromSub(\Illuminate\Support\Facades\DB::table("n")->select("k")->groupBy("k"), "t")->count();', '2'];
        yield 'Yii 2' => ['$n = (int) (new \yii\db\Query())->from("n")->select("k")->groupBy("k")->count();', '2', self::YII2];
        yield 'CakePHP' => ['$q = \Cake\ORM\TableRegistry::getTableLocator()->get("N", ["table" => "n"])->find(); $n = $q->select(["k"])->groupBy("k")->count();', '2'];
        yield 'CodeIgniter' => ['$n = db_connect()->table("n")->select("k")->groupBy("k")->countAllResults();', '2'];
    }

    #[DataProvider('provideGroups')]
    public function testCountsGroups(string $code, string $expected, string $boot = ''): void
    {
        if (str_contains($code, 'db_connect')) {
            $this->addFile('composer.json', '{"require": {"codeigniter4/framework": "^4.5"}}');
        }
        $this->check($expected, "{$code} Model::record('seen', \$n);", $boot . self::GROUPS);
    }

    /** @return iterable<string, array{string, string, 2?: bool}> */
    public static function provideColumnsOfNothing(): iterable
    {
        yield 'PDO' => ['$q = (new \PDO("mysql:host=db"))->query("SELECT id, k AS name, COUNT(*) FROM n WHERE v = 9 GROUP BY id, k"); $seen = [$q->columnCount(), $q->fetchAll()];', '[3, []]'];
        yield 'CodeIgniter' => ['$seen = db_connect()->table("n")->select("id, k AS name")->where("v", 9)->get()->getFieldNames();', "['id', 'name']", true];
        yield 'Laminas' => ['$seen = (new \Laminas\Db\TableGateway\TableGateway("n", new \Laminas\Db\Adapter\Adapter([])))->select(["v" => 9])->getFieldCount();', '3'];
    }

    #[DataProvider('provideColumnsOfNothing')]
    public function testAResultWithoutRowsHasColumns(string $code, string $expected, bool $isCodeIgniter = false): void
    {
        if ($isCodeIgniter) {
            $this->addFile('composer.json', '{"require": {"codeigniter4/framework": "^4.5"}}');
        }
        $this->check($expected, "{$code} Model::record('seen', \$seen);", self::GROUPS);
    }

    /** @return iterable<string, array{string, string, string, int}> parameters, how the lock is taken, what the counterexample says, the exit code */
    public static function provideLocks(): iterable
    {
        $freed = 'release \'x\' (nothing refers to its object any more)';
        yield 'Symfony, kept in a variable' => ['\Symfony\Component\Lock\LockFactory $f', '$lock = $f->createLock("x"); $isMine = $lock->acquire();', '', 0];
        yield 'Symfony, lost at once' => ['\Symfony\Component\Lock\LockFactory $f', '$isMine = $f->createLock("x")->acquire();', $freed, 12];
        yield 'Symfony, lost with the function that took it' => ['\Symfony\Component\Lock\LockFactory $f', '$take = function () use ($f) { $lock = $f->createLock("x"); return $lock->acquire(); }; $isMine = $take();', $freed, 12];
        yield 'Symfony, not released by itself' => ['', '$f = new \Symfony\Component\Lock\LockFactory(new \Symfony\Component\Lock\Store\RedisStore(null)); $isMine = $f->createLock("x", null, false)->acquire();', '', 0];
        yield 'Symfony, a file that is closed' => ['', '$f = new \Symfony\Component\Lock\LockFactory(new \Symfony\Component\Lock\Store\FlockStore()); $isMine = $f->createLock("x", null, false)->acquire();', $freed, 12];
        yield 'Yii 3, kept in a variable' => ['\Yiisoft\Mutex\MutexFactoryInterface $f', '$mutex = $f->create("x"); $isMine = $mutex->acquire();', '', 0];
        yield 'Yii 3, lost at once' => ['\Yiisoft\Mutex\MutexFactoryInterface $f', '$isMine = $f->create("x")->acquire();', 'an object of its name is destroyed', 12];
    }

    #[DataProvider('provideLocks')]
    public function testALockIsFreedWithItsObject(string $parameters, string $take, string $says, int $exitCode): void
    {
        $report = $this->runCode("#[Scenario] class S { public function setUp(): void { Model::table('s', ['n' => 'int']); Model::insert('s', ['n' => 1]); }
            #[Process(times: 2)] public function p({$parameters}): void { {$take} if (\$isMine && Model::rows('s')[0]['n'] > 0) { Model::step('sell'); (new \\PDO('mysql:host=db'))->exec('UPDATE s SET n = n - 1'); } }
            #[Invariant] public function once(): bool { return Model::rows('s')[0]['n'] >= 0; } }");
        self::assertSame($exitCode, $report->exitCode, $report->toText());
        self::assertStringContainsString($says, $report->toText());
    }

    public function testThePagesOfLaravel(): void
    {
        $code = '$n = \Illuminate\Support\Facades\DB::table("n")->orderBy("id"); $p = %s; Model::record("seen", [$p->total(), $p->lastPage(), $p->currentPage(), array_column($p->items(), "v"), $p->hasMorePages(), $p->firstItem()]);
            $p = (clone $n)->offset(0)->simplePaginate(2, page: 1); Model::record("seen", [$p->count(), $p->hasMorePages(), $p->onFirstPage()]);';
        $this->check('[3, 2, 1, [1, 2], true, 1], [2, true, true]', sprintf($code, '(clone $n)->paginate(2)'), self::GROUPS);
        $this->check('[3, 2, 2, [3], false, 3], [2, true, true]', 'app()->instance("request", \Illuminate\Http\Request::create("/items?page=2", "GET")); ' . sprintf($code, '(clone $n)->paginate(2)'), self::GROUPS);
        $this->check('[0, 1, 1, [], false, null], [2, true, true]', sprintf($code, '(clone $n)->where("v", 9)->paginate(2)'), self::GROUPS);
    }

    public function testARequestOfLaravelReadsItsAddress(): void
    {
        $this->check("['1', 'body', 'url', null, 'items/7', 'body'], [['a' => ['x']], 'GET', '/']", '$r = \Illuminate\Http\Request::create("https://shop.test/items/7?n=1&b=url#top", "POST", ["b" => "body"]); Model::record("seen", [$r->input("n"), $r->input("b"), $r->query("b"), $r->post("n"), $r->path(), $r->b]);
            $r = \Illuminate\Http\Request::create("/?a[]=x"); Model::record("seen", [$r->all(), $r->method(), $r->path()]);');
    }

    public function testADestructorOfTheApplicationRunsWhenItsObjectIsGone(): void
    {
        $this->check("'end of a', 'after a', 'end of b', 'after b', 'end of d', 'caught', 'end of e'", 'new Guard("a"); Model::record("seen", "after a"); $b = new Guard("b"); $b = null; Model::record("seen", "after b");
            try { (function () { $d = new Guard("d"); throw new \LogicException(); })(); } catch (\LogicException) { Model::record("seen", "caught"); } $e = new Guard("e");', before: 'class Guard { public function __construct(private string $name) {} public function __destruct() { Model::record("seen", "end of " . $this->name); } }');
    }

    /** @return iterable<string, array{int}> how much memory a process takes: the host looks for cycles when much of it is in use, also while a process waits */
    public static function provideGarbage(): iterable
    {
        yield 'little' => [1];
        yield 'much' => [110_000_000];
    }

    #[DataProvider('provideGarbage')]
    public function testWhatIsInACycleEndsWithItsProcessWhateverTheHostCollects(int $size): void
    {
        $limit = (string) ini_set('memory_limit', (string) (memory_get_usage() + 300_000_000));
        try {
            $report = $this->runCode('#[Scenario] class S { public static $big;
                #[Process] public function p(): void { $a = new Guard(); $a->self = $a; $a = null; $r = new Rows(); $r->rows = [$r->read(), $r]; $r->rows[0]->current(); $r = null;
                    self::$big = str_repeat("x", ' . $size . '); Model::step("one"); Model::record("seen", "made"); Model::step("two"); }
                #[AtEnd] public function ok(): bool { $seen = array_count_values(Model::recorded("seen")); ksort($seen); $seen === ["finally" => 1, "freed" => 1, "made" => 1] or throw new \RuntimeException("SEEN " . json_encode($seen)); return true; } }',
                before: 'class Guard { public $self; public function __destruct() { Model::record("seen", "freed"); } }
                class Rows { public array $rows; public function read(): \Generator { try { yield 1; } finally { Model::record("seen", "finally"); } } }');
        } finally {
            ini_set('memory_limit', $limit);
        }
        self::assertSame('ok', $report->status, $report->toText());
    }

    public function testCakePhpDoesNotSaveWhatIsWrittenThroughAField(): void
    {
        $table = 'class Orders extends \Cake\ORM\Table { public function initialize(array $config): void { $this->setTable("orders"); $this->getSchema()->setColumnType("tags", "json"); } }';
        $code = '$t = new Orders(["alias" => "Orders"]); $o = $t->get(1); $o->tags[] = "b"; $seen = [$o->tags, $o->isDirty()]; %s $t->saveOrFail($o); Model::record("seen", [...$seen, Model::rows("orders")[0]["tags"]]);';
        $setUp = 'Model::table("orders", ["tags" => "json"]); Model::insert("orders", ["tags" => \'["a"]\']);';
        $this->check("[['a', 'b'], false, '[\"a\"]']", sprintf($code, ''), $setUp, $table);
        $this->check("[['a', 'b'], false, '[\"a\", \"b\"]']", sprintf($code, '$o->setDirty("tags");'), $setUp, $table);
    }

    /** @return iterable<string, array{string, string, 2?: string}> methods that the class of the framework has, which `__call` must not deny */
    public static function provideLacking(): iterable
    {
        yield 'a table of CakePHP' => ['(new Orders())->validateUnique(1, []);', 'validateUnique', 'class Orders extends \Cake\ORM\Table {}'];
        yield 'a query of CakePHP' => ['(new Orders())->find()->selectAlso(["a"]);', 'selectAlso', 'class Orders extends \Cake\ORM\Table {}'];
        yield 'a record of Yii 2' => ['(new Order())->isPrimaryKey(["id"]);', 'isPrimaryKey', 'class Order extends \yii\db\ActiveRecord {}'];
        yield 'a component of Yii 2' => ['(new Thing())->detachBehavior("a");', 'detachBehavior', 'class Thing extends \yii\base\Component {}'];
    }

    #[DataProvider('provideLacking')]
    public function testAMethodThatIsNotModelledIsNotCalledUnknown(string $statement, string $method, string $before): void
    {
        $this->expectException(PhpSourceError::class);
        $this->expectExceptionMessage("::{$method}() is not modelled");
        $this->runCode("#[Scenario] class S { public function setUp(): void { Model::table('orders', ['a' => 'int']); } #[Process] public function p(): void { {$statement} } }", before: $before);
    }

    public function testWhatTheFrameworkItselfRefusesIsAnErrorOfTheApplication(): void
    {
        $this->addFile('composer.json', '{"require": {"doctrine/orm": "^3.0"}, "autoload": {"psr-4": {"App\\\\": "src/"}}}');
        $this->addFile('src/Entity/Item.php', '<?php namespace App\Entity; use Doctrine\ORM\Mapping as ORM; #[ORM\Entity] class Item { #[ORM\Id, ORM\GeneratedValue, ORM\Column] public ?int $id = null; #[ORM\Version] public int $version = 1; }');
        try {
            $this->runCode('#[Scenario] class S { #[Process] public function p(\Doctrine\ORM\EntityManagerInterface $em): void { $em->persist(new \App\Entity\Item()); $em->flush(); } }');
            self::fail('It was accepted');
        } catch (PhpSourceError $error) {
            self::assertSame(14, $error->getExitCode(), $error->getMessage());
            self::assertStringContainsString('App\Entity\Item', $error->getMessage());
        }
    }

    public function testPropertiesOfTraitsThatDoNotAgreeAreAnErrorOfPhp(): void
    {
        try {
            $this->runCode('#[Scenario] class S { #[Process] public function p(): void { new Both(); } }', before: 'trait One { private int $n = 1; } class Both { use One; private int $n = 2; }');
            self::fail('It was accepted');
        } catch (PhpSourceError $error) {
            self::assertSame(14, $error->getExitCode(), $error->getMessage());
        }
    }
}
