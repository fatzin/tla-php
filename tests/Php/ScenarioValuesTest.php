<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the database refuses, and the types of what it gives. */
final class ScenarioValuesTest extends TestCase
{
    use RunsScenarioCode;

    private const string LARAVEL = '<?php return new class extends \Illuminate\Database\Migrations\Migration { public function up(): void { \Illuminate\Support\Facades\Schema::create("items", function (\Illuminate\Database\Schema\Blueprint $t) { $t->id(); $t->string("name", 5); $t->tinyInteger("small")->default(0); $t->unsignedInteger("count")->default(0); $t->decimal("price", 5, 2)->default(0); $t->enum("status", ["new", "paid"])->default("new"); $t->date("day")->nullable(); $t->dateTime("at")->nullable(); $t->string("note")->nullable(); }); } };';

    /** A scenario of one process that records what it sees. */
    private function check(string $expected, string $code, string $before = '', string $boot = '', string $setUp = ''): void
    {
        $report = $this->runCode("#[Scenario] class S {
            public function boot(): void { {$boot} }
            public function setUp(): void { {$setUp} }
            private function fails(\\Closure \$call): string { try { \$call(); } catch (\\Throwable \$e) { if (\$e instanceof \\Doctrine\\DBAL\\Exception\\DriverException) { return \$e->getSQLState() . ' ' . \$e->getCode(); } \$pdo = \$e; while (!isset(\$pdo->errorInfo) && \$pdo->getPrevious()) { \$pdo = \$pdo->getPrevious(); } return (\$pdo->errorInfo[0] ?? '?') . ' ' . (\$pdo->errorInfo[1] ?? \$e->getCode()); } return 'ok'; }
            #[Process] public function run(): void { {$code} }
            #[AtEnd] public function same(): bool { return Model::recorded('seen') === [{$expected}]; }
        }", before: $before);
        self::assertSame('ok', $report->status, $report->toText());
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideValues(): iterable
    {
        yield 'too long' => ["['name' => 'abcdef']", '22001 1406'];
        yield 'as long as it may be, in characters' => ["['name' => 'áéíóú']", 'ok'];
        yield 'spaces that do not fit' => ["['name' => 'abc     ']", 'ok'];
        yield 'over 255 without a length' => ["['note' => str_repeat('x', 256)]", '22001 1406'];
        yield 'TINYINT' => ["['small' => 128]", '22003 1264'];
        yield 'the least TINYINT' => ["['small' => -128]", 'ok'];
        yield 'unsigned below 0' => ["['count' => -1]", '22003 1264'];
        yield 'the most of an unsigned INT' => ["['count' => 4294967295]", 'ok'];
        yield 'over an unsigned INT' => ["['count' => 4294967296]", '22003 1264'];
        yield 'DECIMAL(5, 2)' => ["['price' => 1000]", '22003 1264'];
        yield 'a decimal that is rounded' => ["['price' => '999.994']", 'ok'];
        yield 'a decimal that is rounded up to one that does not fit' => ["['price' => '999.995']", '22003 1264'];
        yield 'text in an integer' => ["['count' => 'abc']", 'HY000 1366'];
        yield 'text after a number' => ["['count' => '12abc']", '01000 1265'];
        yield 'ENUM' => ["['status' => 'lost']", '01000 1265'];
        yield 'a day that is not' => ["['day' => '2026-02-30']", '22007 1292'];
        yield 'a time zone as Z' => ["['at' => '2026-03-04T05:06:07Z']", '22007 1292'];
        yield 'a time with an offset' => ["['at' => '2026-03-04T05:06:07+00:00']", 'ok'];
        yield 'no value' => ["['name' => null]", '23000 1048'];
    }

    #[DataProvider('provideValues')]
    public function testRefusesWhatDoesNotFitItsColumn(string $values, string $answer): void
    {
        $this->addFile('database/migrations/2026_01_01_000000_items.php', self::LARAVEL);
        $table = '\Illuminate\Support\Facades\DB::table("items")';
        $this->check("'{$answer}', '{$answer}'", "\$new = {$values} + ['name' => 'a']; Model::record('seen', \$this->fails(fn () => {$table}->insert(\$new)));
            {$table}->insert(['name' => 'b']); \$last = {$table}->max('id'); Model::record('seen', \$this->fails(fn () => {$table}->where('id', \$last)->update({$values})));");
    }

    public function testWithoutTheStrictModeAValueIsMadeToFit(): void
    {
        $this->addFile('database/migrations/2026_01_01_000000_items.php', self::LARAVEL);
        $this->addFile('config/database.php', '<?php return ["default" => "mysql", "connections" => ["mysql" => ["driver" => "mysql", "strict" => false]]];');
        $this->check("['abcde', 127, 0, '999.99', '', '0000-00-00'], ['', 0]", '$t = \Illuminate\Support\Facades\DB::table("items"); (clone $t)->insert(["name" => "abcdef", "small" => 300, "count" => -5, "price" => 5000, "status" => "lost", "day" => "2026-02-30"]);
            $row = (clone $t)->first(); Model::record("seen", [$row->name, $row->small, $row->count, $row->price, $row->status, $row->day]);
            (clone $t)->insert(["small" => "abc"]); $row = (clone $t)->orderByDesc("id")->first(); Model::record("seen", [$row->name, $row->small]);');
    }

    public function testInsertIgnoreMakesValuesFit(): void
    {
        $this->addFile('database/migrations/2026_01_01_000000_items.php', self::LARAVEL);
        $this->check("1, ['abcde', 127]", '$t = \Illuminate\Support\Facades\DB::table("items"); Model::record("seen", (clone $t)->insertOrIgnore(["name" => "abcdef", "small" => 300])); $row = (clone $t)->first(); Model::record("seen", [$row->name, $row->small]);');
    }

    /** @return iterable<string, array{string, string, string}> how each framework says what a column has room for */
    public static function provideColumns(): iterable
    {
        yield 'Yii 2' => ['$add = fn ($v) => \Yii::$app->db->createCommand()->insert("items", $v)->execute();', 'new \yii\web\Application(["components" => ["db" => ["dsn" => "mysql:host=db"]]]);', '(new class extends \yii\db\Migration { public function safeUp() { $this->createTable("items", ["id" => $this->primaryKey(), "name" => $this->string(5), "small" => $this->tinyInteger(), "price" => $this->decimal(5, 2)]); } })->safeUp();'];
        yield 'Yii 2 with SQL' => ['$add = fn ($v) => \Yii::$app->db->createCommand()->insert("items", $v)->execute();', 'new \yii\web\Application(["components" => ["db" => ["dsn" => "mysql:host=db"]]]);', '(new class extends \yii\db\Migration { public function safeUp() { $this->createTable("items", ["id" => "pk", "name" => "varchar(5)", "small" => "tinyint", "price" => "decimal(5,2)"]); } })->safeUp();'];
        yield 'Yii 3' => ['$db = \TlaPhp\Php\Container::get()->make(\Yiisoft\Db\Connection\ConnectionInterface::class); $add = fn ($v) => $db->createCommand()->insert("items", $v)->execute();', '', '', ['src/Migration/M1.php' => '<?php namespace App\Migration; use Yiisoft\Db\Schema\Column\ColumnBuilder; final class M1 implements \Yiisoft\Db\Migration\RevertibleMigrationInterface { public function up(\Yiisoft\Db\Migration\MigrationBuilder $b): void { $b->createTable("items", ["id" => ColumnBuilder::primaryKey(), "name" => ColumnBuilder::string(5), "small" => ColumnBuilder::tinyint(), "price" => ColumnBuilder::decimal(5, 2)]); } public function down(\Yiisoft\Db\Migration\MigrationBuilder $b): void {} }', 'composer.json' => '{"autoload": {"psr-4": {"App\\\\": "src/"}}}']];
        yield 'CakePHP' => ['$db = \Cake\Datasource\ConnectionManager::get("default"); $add = fn ($v) => $db->insert("items", $v);', '', '', ['config/Migrations/20240101000000_CreateItems.php' => '<?php class CreateItems extends \Migrations\AbstractMigration { public function change(): void { $this->table("items")->addColumn("name", "string", ["limit" => 5, "null" => true])->addColumn("small", "tinyinteger", ["null" => true])->addColumn("price", "decimal", ["precision" => 5, "scale" => 2, "null" => true])->create(); } }']];
        yield 'CodeIgniter' => ['$db = db_connect(); $add = fn ($v) => $db->table("items")->insert($v);', '', '', ['app/Database/Migrations/2024-01-01-000000_Items.php' => '<?php namespace App\Database\Migrations; class Items extends \CodeIgniter\Database\Migration { public function up() { $this->forge->addField(["id" => ["type" => "INT", "auto_increment" => true], "name" => ["type" => "VARCHAR", "constraint" => 5, "null" => true], "small" => ["type" => "TINYINT", "constraint" => 1, "null" => true], "price" => ["type" => "DECIMAL", "constraint" => "5,2", "null" => true]]); $this->forge->addKey("id", true); $this->forge->createTable("items"); } public function down() {} }', 'composer.json' => '{"require": {"codeigniter4/framework": "^4.5"}, "autoload": {"psr-4": {"App\\\\": "app/"}}}']];
        yield 'Model::table' => ['$db = new \PDO("mysql:host=db"); $add = fn ($v) => $db->prepare("INSERT INTO items (" . array_key_first($v) . ") VALUES (?)")->execute(array_values($v));', '', 'Model::table("items", ["name" => "?string(5)", "small" => "?tinyint", "price" => "?decimal(5,2)"]);'];
    }

    /** @param array<string, string> $files */
    #[DataProvider('provideColumns')]
    public function testEachFrameworkGivesTheSizesOfItsColumns(string $add, string $boot, string $setUp, array $files = []): void
    {
        foreach ($files as $path => $text) {
            $this->addFile($path, $text);
        }
        $this->check("'1406', 'ok', '1264', 'ok', '1264', 'ok'", "{$add} foreach ([['name' => 'abcdef'], ['name' => 'abcde'], ['small' => 128], ['small' => 127], ['price' => '1000'], ['price' => '999.99']] as \$v) { Model::record('seen', substr(\$this->fails(fn () => \$add(\$v)), -4)); }", boot: $boot, setUp: $setUp);
    }

    public function testDoctrineGivesTheSizesOfItsColumns(): void
    {
        $this->addFile('composer.json', '{"require": {"doctrine/orm": "^3.0"}, "autoload": {"psr-4": {"App\\\\": "src/"}}}');
        $this->addFile('src/Entity/Item.php', <<<'PHP'
            <?php
            namespace App\Entity;
            use Doctrine\ORM\Mapping as ORM;
            #[ORM\Entity] class Item {
                #[ORM\Id, ORM\GeneratedValue, ORM\Column] public ?int $id = null;
                public function __construct(#[ORM\Column(length: 5)] public string $name, #[ORM\Column(type: 'smallint')] public int $small = 0, #[ORM\Column] public string $note = '') {}
            }
            PHP);
        $this->check("'22001 1406', '22003 1264', '22001 1406', 'ok'", '$db = \TlaPhp\Php\Container::get()->make(\Doctrine\ORM\EntityManagerInterface::class)->getConnection();
            foreach ([["abcdef", 0, ""], ["a", 40000, ""], ["a", 1, str_repeat("x", 256)], ["abcde", 32767, "y"]] as [$name, $small, $note]) { Model::record("seen", $this->fails(fn () => $db->insert("Item", ["name" => $name, "small" => $small, "note" => $note]))); }');
    }

    private const string SETUP = 'Model::table("n", ["v" => "int", "price" => "decimal(8,2)", "size" => "decimal(5,0)", "ratio" => "?float"]); Model::table("m", ["n_id" => "int", "v" => "int"]); Model::table("none", ["v" => "int"]); $db = new \PDO("mysql:host=db"); ';
    private const string ROWS = '$db = new \PDO("mysql:host=db"); $db->exec("INSERT INTO n (id, v, price, size, ratio) VALUES (1, 4, \'2.50\', 9, 0.5), (2, 8, \'0.10\', 12, 0.25)"); $db->exec("INSERT INTO m (id, n_id, v) VALUES (1, 1, 1)"); ';

    /** @return iterable<string, array{string, string}> what MySQL gives to PDO */
    public static function provideTypes(): iterable
    {
        yield 'SUM of integers' => ['SELECT SUM(v) FROM n', "'12'"];
        yield 'AVG of integers' => ['SELECT AVG(v) FROM n', "'6.0000'"];
        yield 'SUM of decimals' => ['SELECT SUM(price) FROM n', "'2.60'"];
        yield 'AVG of decimals' => ['SELECT AVG(price) FROM n', "'1.300000'"];
        yield 'SUM of floats' => ['SELECT SUM(ratio) FROM n', '0.75'];
        yield 'SUM of nothing' => ['SELECT SUM(v) FROM none', 'null'];
        yield 'COALESCE of a sum' => ['SELECT COALESCE(SUM(v), 0) FROM none', "'0'"];
        yield 'COALESCE of a sum of decimals' => ['SELECT COALESCE(SUM(price), 0) FROM n WHERE id = 9', "'0.00'"];
        yield 'COUNT' => ['SELECT COUNT(*) FROM n', '2'];
        yield 'MAX of integers' => ['SELECT MAX(v) FROM n', '8'];
        yield 'a decimal and an integer' => ['SELECT price * v FROM n WHERE id = 1', "'10.00'"];
        yield 'a division' => ['SELECT v / 3 FROM n WHERE id = 1', "'1.3333'"];
        yield 'decimals are exact' => ['SELECT price + 0.2 FROM n WHERE id = 2', "'0.30'"];
        yield 'CAST' => ['SELECT CAST(v AS DECIMAL(10, 2)) FROM n WHERE id = 1', "'4.00'"];
        yield 'decimals without a point are in order' => ['SELECT id FROM n ORDER BY size DESC', '2'];
        yield 'an alias in ORDER BY comes before a column' => ['SELECT -v AS id FROM n ORDER BY id', '-8'];
        yield 'an alias in GROUP BY' => ['SELECT v * 0 AS zero, COUNT(*) FROM n GROUP BY zero', '0'];
        yield 'groups in order of their sum' => ['SELECT n.id FROM n GROUP BY n.id ORDER BY SUM(size) DESC', '2'];
    }

    #[DataProvider('provideTypes')]
    public function testGivesTheTypesOfMySql(string $sql, string $value): void
    {
        $this->check($value, self::ROWS . 'Model::record("seen", $db->query("' . $sql . '")->fetchColumn());', setUp: self::SETUP);
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideNames(): iterable
    {
        foreach (['n', 'none'] as $table) {
            yield "SELECT, {$table}" => ["SELECT wrong FROM {$table}", '42S22 1054'];
            yield "WHERE, {$table}" => ["SELECT * FROM {$table} WHERE id = 99 AND wrong = 1", '42S22 1054'];
            yield "ORDER BY, {$table}" => ["SELECT * FROM {$table} ORDER BY wrong", '42S22 1054'];
            yield "GROUP BY, {$table}" => ["SELECT COUNT(*) FROM {$table} GROUP BY wrong", '42S22 1054'];
            yield "UPDATE, {$table}" => ["UPDATE {$table} SET wrong = 1", '42S22 1054'];
            yield "UPDATE with a condition, {$table}" => ["UPDATE {$table} SET v = 1 WHERE wrong = 1", '42S22 1054'];
            yield "DELETE, {$table}" => ["DELETE FROM {$table} WHERE wrong = 1", '42S22 1054'];
        }
        yield 'a subquery' => ['SELECT * FROM none WHERE EXISTS (SELECT 1 FROM m WHERE m.n_id = none.wrong)', '42S22 1054'];
        yield 'a subquery that names the outer table' => ['SELECT * FROM none WHERE EXISTS (SELECT 1 FROM m WHERE m.n_id = none.id)', 'ok'];
        yield 'an alias that is not of WHERE' => ['SELECT v AS w FROM none WHERE w = 1', '42S22 1054'];
        yield 'an alias in HAVING' => ['SELECT v AS w FROM none HAVING w = 1', 'ok'];
        yield 'a table that is not there' => ['SELECT * FROM none WHERE other.v = 1', '42S22 1054'];
        yield 'a column of two tables' => ['SELECT * FROM n JOIN m ON m.n_id = n.id WHERE v = 1', '23000 1052'];
        yield 'a column of two tables that is selected' => ['SELECT n.v FROM n JOIN m ON m.n_id = n.id ORDER BY v', 'ok'];
        yield 'the row that was not inserted' => ['INSERT INTO none (id, v) VALUES (1, 1) ON CONFLICT (id) DO UPDATE SET v = v + excluded.v', 'ok'];
    }

    #[DataProvider('provideNames')]
    public function testFindsAWrongColumnBeforeItReadsARow(string $sql, string $answer): void
    {
        $this->check("'{$answer}'", self::ROWS . 'Model::record("seen", $this->fails(fn () => $db->query("' . $sql . '")));', setUp: self::SETUP);
    }

    public function testRefusesDecimalsThatAreTooLongForIt(): void
    {
        $this->expectExceptionMessage('Decimals of more than 18 digits are not modelled');
        $this->check('', 'Model::table("n", ["price" => "decimal(30,2)"]); (new \PDO("mysql:host=db"))->exec("INSERT INTO n (price) VALUES (\'12345678901234567890.12\')");');
    }

    public function testYiiCastsValuesToTheTypeOfTheirColumn(): void
    {
        $this->check("[0, null, 1, '1.50'], '22001 1406'", '$db = \Yii::$app->db; $db->createCommand()->insert("t", ["n" => "abc", "m" => "", "flag" => 5, "price" => "1.5", "name" => "a"])->execute();
            $row = $db->createCommand("SELECT * FROM t")->queryOne(); Model::record("seen", [$row["n"], $row["m"], $row["flag"], $row["price"]]);
            Model::record("seen", $this->fails(fn () => $db->createCommand()->update("t", ["name" => "abc"])->execute()));', boot: 'new \yii\web\Application(["components" => ["db" => ["dsn" => "mysql:host=db"]]]);', setUp: '(new class extends \yii\db\Migration { public function up() { $this->createTable("t", ["id" => $this->primaryKey(), "n" => $this->integer(), "m" => $this->integer(), "flag" => $this->boolean(), "price" => $this->decimal(5, 2), "name" => $this->char(2)]); } })->up();');
    }

    public function testSmallThingsOfYii(): void
    {
        $this->check("[null, true, false, false], ['int', 'text'], ['literal', 'nested', true], [2, 1], 'yii\\\\base\\\\InvalidRouteException', 'yii\\\\di\\\\NotInstantiableException', ['12', '6.0000', 8]", <<<'PHP'
            $cache = \Yii::$app->cache; $cache->set('k', null); Model::record('seen', [$cache->get('k'), $cache->exists('k'), $cache->get('x'), $cache->exists('x')]);
            $cache->set(5, 'int'); $cache->set('5', 'text'); Model::record('seen', [$cache->get(5), $cache->get('5')]);
            $a = ['a.b' => 'literal', 'a' => ['b' => 'x', 'c' => 'nested']]; $h = \yii\helpers\ArrayHelper::class; Model::record('seen', [$h::getValue($a, 'a.b'), $h::getValue($a, 'a.c'), $h::keyExists('A', $a, false)]);
            $c = new \yii\base\Component(); $log = []; $c->on('e', function () use (&$log) { $log[] = 1; }); $c->on('e', function () use (&$log) { $log[] = 2; }, null, false); $c->trigger('e'); Model::record('seen', $log);
            foreach ([fn () => (new \yii\web\Controller('site', \Yii::$app))->runAction('missing'), fn () => \Yii::$container->get(\yii\queue\JobInterface::class)] as $call) { try { $call(); } catch (\Throwable $e) { Model::record('seen', $e::class); } }
            foreach ([4, 8] as $v) { \Yii::$app->db->createCommand()->insert('n', ['v' => $v])->execute(); }
            $q = (new \yii\db\Query())->from('n'); Model::record('seen', [$q->sum('v'), $q->average('v'), $q->max('v')]);
            PHP, boot: 'new \yii\web\Application(["components" => ["db" => ["dsn" => "mysql:host=db"]]]);', setUp: 'Model::table("n", ["v" => "int"]);');
    }

    /** @return iterable<string, array{string, string, string}> SUM() and MAX() as each framework gives them */
    public static function provideAggregates(): iterable
    {
        yield 'Laravel' => ['$q = \Illuminate\Support\Facades\DB::table("n"); $seen = [$q->sum("v"), $q->avg("v"), $q->max("v")];', "['12', '6.0000', 8]", ''];
        yield 'CakePHP' => ['$q = \Cake\ORM\TableRegistry::getTableLocator()->get("N", ["table" => "n"])->find(); $r = $q->select(["s" => $q->func()->sum("v"), "i" => $q->func()->sum("v", ["integer"]), "m" => $q->func()->max("v"), "c" => $q->func()->count("*")])->first(); $seen = [$r->s, $r->i, $r->m, $r->c];', '[12.0, 12, 8.0, 2]', ''];
        yield 'CodeIgniter' => ['$r = db_connect()->table("n")->selectSum("v", "s")->selectAvg("v", "a")->selectMax("v", "m")->get()->getRow(); $seen = [$r->s, $r->a, $r->m];', "['12', '6.0000', '8']", '{"require": {"codeigniter4/framework": "^4.5"}}'];
        yield 'Doctrine' => ['$r = \TlaPhp\Php\Container::get()->make(\Doctrine\ORM\EntityManagerInterface::class)->getConnection()->fetchAssociative("SELECT SUM(v) AS s, MAX(v) AS m FROM n"); $seen = [$r["s"], $r["m"]];', "['12', 8]", ''];
    }

    #[DataProvider('provideAggregates')]
    public function testEachFrameworkGivesASumAsItDoesInReality(string $code, string $expected, string $composer): void
    {
        if ($composer !== '') {
            $this->addFile('composer.json', $composer);
        }
        $this->check($expected, "{$code} Model::record('seen', \$seen);", setUp: 'Model::table("n", ["v" => "int"]); Model::insert("n", ["v" => 4]); Model::insert("n", ["v" => 8]);');
    }

    public function testCodeIgniterWithoutStrictOnCutsATextThatIsTooLong(): void
    {
        $this->addFile('composer.json', '{"require": {"codeigniter4/framework": "^4.5"}, "autoload": {"psr-4": {"Config\\\\": "app/Config/"}}}');
        $config = '<?php namespace Config; class Database extends \CodeIgniter\Database\Config { public string $defaultGroup = "default"; public array $default = ["DBDriver" => "MySQLi", "strictOn" => STRICT]; }';
        foreach (['false' => "'abc'", 'true' => '1406'] as $isStrict => $expected) {
            $this->addFile('app/Config/Database.php', str_replace('STRICT', $isStrict, $config));
            $this->check($expected, '$db = db_connect(); try { $db->table("n")->insert(["name" => "abcd"]); $seen = $db->table("n")->get()->getRow()->name; } catch (\Throwable $e) { $seen = $e->getCode(); } Model::record("seen", $seen);', setUp: 'Model::table("n", ["name" => "string(3)"]);');
        }
    }
}
