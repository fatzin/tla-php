<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ForeignKeyTest extends TestCase
{
    use RunsScenarioCode;

    /** @return iterable<string, array{string, string}> */
    public static function provideRows(): iterable
    {
        yield 'by the next number' => ['INSERT INTO s (p) VALUES (1)', '1'];
        yield 'by its own number' => ['INSERT INTO s (id, p) VALUES (7, 7)', '1'];
        yield 'changed to itself' => ['INSERT INTO s (id, p) VALUES (7, NULL); UPDATE s SET p = 7', '1'];
        yield 'of nobody' => ['INSERT INTO s (id, p) VALUES (7, 8)', '0'];
        yield 'of nobody, and nobody asks' => ['SET FOREIGN_KEY_CHECKS=0; INSERT INTO s (id, p) VALUES (7, 8)', '1'];
        yield 'of nobody, and it is asked again' => ['SET FOREIGN_KEY_CHECKS=0; SET @@SESSION.foreign_key_checks = 1; INSERT INTO s (id, p) VALUES (7, 8)', '0'];
        yield 'to one that goes away' => ['INSERT INTO s (id, p) VALUES (7, NULL), (8, 7); SET foreign_key_checks = OFF; DELETE FROM s WHERE id = 7', '1'];
    }

    /** The root of a tree is its own parent, and MySQL takes such a row. */
    #[DataProvider('provideRows')]
    public function testARowMayReferToItself(string $statements, string $count): void
    {
        $calls = implode(' ', array_map(static fn (string $one) => "\$pdo->exec('{$one}');", explode('; ', $statements)));
        $report = $this->runCode('#[Scenario] class S {
            public function setUp(\PDO $pdo): void { $pdo->exec("CREATE TABLE s (id INT AUTO_INCREMENT PRIMARY KEY, p INT, FOREIGN KEY (p) REFERENCES s (id))"); }
            #[Process] public function add(\PDO $pdo): void { try { ' . $calls . ' } catch (\PDOException) {} }
            #[AtEnd] public function isThere(): bool { return count(Model::rows("s")) === ' . $count . '; } }');
        self::assertSame('ok', $report->status, $report->toText());
    }
}
