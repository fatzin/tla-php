<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A deadlock ends the whole transaction in MySQL, savepoints included, and the driver only hears of it with the next statement that works.
 * PostgreSQL keeps it, and refuses everything until the program goes back to a savepoint.
 * The nested-deadlocks.json of both in tests/fixtures have what PDO and the real frameworks (DBAL 4.6, Laravel 13, CakePHP 5, Yii 2.0 and Yii DB 2) said then, on MySQL 8.4 and PostgreSQL 18.
 */
final class NestedDeadlockTest extends TestCase
{
    use RunsScenarioCode;

    /** How each framework is asked: what process() gets, and [statement, begin, commit, rollBack, level, transaction with a closure]. */
    private const array FRAMEWORKS = [
        'pdo' => ['ext-pdo', '*', '', '$c = new \PDO("mysql:host=db");', '[$c->exec(...), fn () => $c->inTransaction() ? $c->exec("SAVEPOINT a") : $c->beginTransaction(), $c->commit(...), fn () => $c->exec("ROLLBACK TO SAVEPOINT a"), $c->inTransaction(...), null]'],
        'doctrine' => ['doctrine/orm', '^3.0', '\Doctrine\ORM\EntityManagerInterface $em', '$c = $em->getConnection();', '[$c->executeStatement(...), $c->beginTransaction(...), $c->commit(...), $c->rollBack(...), $c->getTransactionNestingLevel(...), $c->transactional(...)]'],
        'laravel' => ['laravel/framework', '^13.0', '', '$c = \Illuminate\Support\Facades\DB::connection();', '[$c->update(...), $c->beginTransaction(...), $c->commit(...), $c->rollBack(...), $c->transactionLevel(...), $c->transaction(...)]'],
        'cakephp' => ['cakephp/cakephp', '^5.0', '', '$c = \Cake\Datasource\ConnectionManager::get("default"); $c->enableSavePoints(true);', '[fn ($s) => $c->execute($s)->rowCount(), $c->begin(...), $c->commit(...), $c->rollback(...), fn () => $c->inTransaction(), $c->transactional(...)]'],
        'yii2' => ['yiisoft/yii2', '^2.0', '', '$c = \Yii::$app->db; $t = null;', '[fn ($s) => $c->createCommand($s)->execute(), function () use ($c, &$t) { $t = $c->beginTransaction(); }, function () use (&$t) { $t->commit(); }, function () use (&$t) { $t->rollBack(); }, function () use (&$t) { return $t?->level; }, $c->transaction(...)]'],
        'yii3' => ['yiisoft/db', '^2.0', '\Yiisoft\Db\Connection\ConnectionInterface $c', '$t = null;', '[fn ($s) => $c->createCommand($s)->execute(), function () use ($c, &$t) { $t = $c->beginTransaction(); }, function () use (&$t) { $t->commit(); }, function () use (&$t) { $t->rollBack(); }, function () use (&$t) { return $t?->getLevel(); }, $c->transaction(...)]'],
    ];

    /** @return iterable<string, array{string, string, string|list<string>, list<string>}> */
    public static function provideAnswers(): iterable
    {
        foreach (['mysql', 'postgres'] as $database) {
            $recorded = json_decode((string) file_get_contents(__DIR__ . "/../fixtures/{$database}/nested-deadlocks.json"), true, flags: JSON_THROW_ON_ERROR);
            foreach ($recorded['answers'] as $framework => $answers) {
                foreach ($answers as $case => $said) {
                    yield "{$framework} on {$database}: {$case}" => [$database, $framework, $recorded['steps'][$case], $said];
                }
            }
        }
    }

    /**
     * @param string|list<string> $steps
     * @param list<string> $said
     */
    #[DataProvider('provideAnswers')]
    public function testSaysWhatTheRealOneDid(string $database, string $framework, string|array $steps, array $said): void
    {
        [$package, $version, $given, $connect, $calls] = self::FRAMEWORKS[$framework];
        $this->addFile('composer.json', json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/']], 'require' => [$package => $version]], JSON_THROW_ON_ERROR));
        $work = match ($steps) {
            'closures' => '$say("all", fn () => $in(fn () => $in($lock)));',
            'caught' => '$say("all", fn () => $in(function () use ($in, $lock, $write) { try { $in($lock); } catch (\Throwable) {} $write(); return 5; }));',
            'again' => '$n = 0; $say("all", fn () => $in(function () use (&$n, $in, $lock, $write) { return $n++ === 0 ? $in($lock) : $in($write); }, 2));',
            default => implode(' ', array_map(static fn (string $step) => "\$say('{$step}', \${$step});", $steps)),
        };
        $dsn = $database === 'postgres' ? 'pgsql:host=db' : 'mysql:host=db';
        $report = $this->runCode(str_replace('mysql:host=db', $dsn, '#[Scenario] class S {
            public function setUp(): void { $p = new \PDO("mysql:host=db"); $p->exec("CREATE TABLE r (id INT PRIMARY KEY, n INT NOT NULL)"); $p->exec("INSERT INTO r VALUES (1, 0), (2, 0), (3, 0)"); }
            #[Process] public function one(' . $given . '): void {
                ' . $connect . '
                [$sql, $begin, $commit, $rollBack, $level, $in] = ' . $calls . ';
                $said = []; $isHit = false;
                $say = function (string $name, $do) use (&$said, $level) { try { $r = $do(); $text = json_encode($r); } catch (\Throwable $e) { $text = $e::class . " " . json_encode($e->getCode()) . " " . preg_replace("/^\[default\] | \(Connection: \w+\)$/", "", explode("\n", $e->getMessage())[0]); } $said[] = "$name: $text, level " . json_encode($level()); };
                $lock = function () use ($sql, &$isHit) { $sql("UPDATE r SET n = n + 1 WHERE id = 1"); try { $sql("UPDATE r SET n = n + 1 WHERE id = 2"); } catch (\Throwable $e) { $isHit = true; throw $e; } };
                $write = fn () => $sql("UPDATE r SET n = 7 WHERE id = 3");
                ' . $work . '
                if ($isHit) { Model::record("said", [...$said, "third row: " . Model::rows("r")[2]["n"]]); }
            }
            #[Process] public function other(): void { try { $p = new \PDO("mysql:host=db"); $p->beginTransaction(); $p->exec("UPDATE r SET n = n + 100 WHERE id = 2"); $p->exec("UPDATE r SET n = n + 100 WHERE id = 1"); $p->commit(); } catch (\PDOException) {} }
            #[Invariant] public function saysOther(): bool { return in_array(Model::recorded("said"), [[], [self::EXPECTED]], true); }
            #[Invariant] public function saysTheSame(): bool { return Model::recorded("said") === []; }
            const EXPECTED = ' . var_export($said, true) . ';
        }'), ['database' => $database]);
        self::assertStringContainsString('saysTheSame', (string) $report->violated, $report->toText());
    }
}
