<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Tables that only the connection that made them has, as Doctrine makes them for UPDATE and DELETE of entities that inherit. */
final class TemporaryTablesTest extends TestCase
{
    use RunsScenarioCode;

    private const string ITEMS = "Model::table('items', ['name' => '?string(20)', 'stock' => 'int'], []);";

    /** @return iterable<string, array{string, string}> */
    public static function provideDatabases(): iterable
    {
        yield 'mysql' => ['mysql', 'mysql:host=db;dbname=app'];
        yield 'postgres' => ['postgres', 'pgsql:host=db;dbname=app'];
    }

    /** Each step of fixtures/temporary-tables.php gives what PDO gave with the real database. */
    #[DataProvider('provideDatabases')]
    public function testAnswersAsTheRealDatabase(string $database, string $dsn): void
    {
        $steps = str_replace(["<?php\n", "declare(strict_types=1);\n", "namespace TlaPhpAnswers;\n"], '', (string) file_get_contents(__DIR__ . '/../fixtures/temporary-tables.php'));
        $report = $this->runCode("#[Scenario(database: '{$database}')] class S { public function setUp(): void { " . self::ITEMS . ' }
            #[Process] public function p(): void {
                $db = new \PDO("' . $dsn . '", "me", "secret");
                foreach (steps() as $name => $step) {
                    try { $answer = $step($db); } catch (\PDOException $e) { $answer = [$e->getCode(), $e->getMessage(), $e->errorInfo]; }
                    Model::record("answers", [$name => $answer]);
                }
                throw new \LogicException("answers " . json_encode(Model::recorded("answers"), JSON_PRESERVE_ZERO_FRACTION));
            } }', before: $steps);
        self::assertSame(1, preg_match('/answers (\[.*\])/', $report->toText(), $match), $report->toText());
        $answers = array_merge(...json_decode($match[1], true, flags: JSON_THROW_ON_ERROR));
        $expected = json_decode((string) file_get_contents(__DIR__ . "/../fixtures/{$database}/temporary-tables.json"), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(array_keys($expected), array_keys($answers));
        foreach ($expected as $name => $answer) {
            self::assertSame(self::simplify($answer), self::simplify($answers[$name]), $name);
        }
    }

    /** Leaves out where in the statement it is wrong, which row was there, and the name of the database. */
    private static function simplify(mixed $answer): mixed
    {
        return is_array($answer) ? array_map(self::simplify(...), $answer) : (is_string($answer) ? preg_replace(['/\n(?:LINE \d|DETAIL).*$/s', "/(?<=Table ')app\./"], '', $answer) : $answer);
    }

    /** Each process has its own, so that both take the last one: the condition was checked before, for the other table. */
    #[DataProvider('provideDatabases')]
    public function testEachProcessHasItsOwn(string $database, string $dsn): void
    {
        $code = fn (string $again) => "#[Scenario(database: '{$database}')] class S { public function setUp(): void { " . self::ITEMS . ' Model::insert("items", ["name" => "a", "stock" => 1]); }
            #[Process(times: 2)] public function take(): void {
                $db = new \PDO("' . $dsn . '", "me", "secret");
                $db->exec("CREATE TEMPORARY TABLE ids (id INT NOT NULL, PRIMARY KEY(id))");
                $db->exec("INSERT INTO ids (id) SELECT id FROM items WHERE stock > 0");
                $db->exec("UPDATE items SET stock = stock - 1 WHERE id IN (SELECT id FROM ids)' . $again . '");
            }
            #[AtEnd] public function isNeverNegative(): bool { return Model::rows("items")[0]["stock"] >= 0; } }';
        $report = $this->runCode($code(''));
        self::assertStringContainsString('items 1: stock 0 -> -1', $report->toText());
        self::assertStringContainsString('insert into ids (id) select id from items where stock > 0', $report->toText());
        self::assertStringNotContainsString('__of_', $report->toText());
        self::assertSame('ok', $this->runCode($code(' AND stock > 0'))->status);
    }
}
