<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A transaction that adds a row and deletes it again keeps its unique key until it ends, in MySQL and in PostgreSQL. */
final class DeletedKeyTest extends TestCase
{
    use RunsScenarioCode;

    private const string SCENARIO = '#[Scenario(database: "DB", isolation: "read committed")] class S {
        public function setUp(): void { Model::table("locks", ["id" => "int", "name" => "string"], [["name"]]); }
        #[Process] public function one(\PDO $db): void { $this->take($db, "a", "b"); }
        #[Process] public function two(\PDO $db): void { $this->take($db, "b", "a"); }
        private function take(\PDO $db, string $first, string $second): void {
            $db->beginTransaction();
            try {
                foreach ([$first, $second] as $name) {
                    BEFORE
                    $db->exec("INSERT INTO locks (name) VALUES (\'{$name}\')");
                    $db->exec("DELETE FROM locks WHERE name = \'{$name}\'");
                    AFTER
                }
                $db->commit();
            } catch (\PDOException $e) { Model::record("failed"); }
        }
        #[AtEnd] public function nobodyFails(): bool { return Model::recorded("failed") === []; } }';

    /** @return iterable<string, array{string, string, string, string}> */
    public static function giveCases(): iterable
    {
        foreach (['mysql', 'postgres'] as $database) {
            yield "two locks in the other order, {$database}" => [$database, '', '', 'violation'];
            yield "undone with a savepoint, {$database}" => [$database, '$db->exec("SAVEPOINT s");', '$db->exec("ROLLBACK TO SAVEPOINT s");', 'ok'];
        }
    }

    #[DataProvider('giveCases')]
    public function testKeepsTheKey(string $database, string $before, string $after, string $status): void
    {
        $report = $this->runCode(str_replace(['DB', 'BEFORE', 'AFTER'], [$database, $before, $after], self::SCENARIO));
        self::assertSame($status, $report->status, $report->toText());
    }
}
