<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\TestCase;

/** Code that asks again and again until something is free, as locks in a database do. */
final class WaitingLoopTest extends TestCase
{
    use RunsScenarioCode;

    private const string SCENARIO = '#[Scenario] class S {
        public function setUp(): void { Model::table("locks", ["name" => "string"], [["name"]]); Model::table("items", ["n" => "int"]); Model::insert("items", ["n" => 0]); }
        #[Process(times: 2)] public function add(\PDO $db): void {
            GIVE_UP
            while ($db->exec("INSERT IGNORE INTO locks (name) VALUES (\'a\')") === 0) { ASK usleep(250000); }
            $n = $db->query("SELECT n FROM items")->fetchColumn();
            $db->exec("UPDATE items SET n = " . ($n + 1));
            $db->exec("DELETE FROM locks");
            Model::record("done");
        }
        #[AtEnd] public function both(): bool { return Model::rows("items")[0]["n"] === 2; } }';

    /** The clock stands still while the other works, so asking again would never end. */
    public function testWaitsUntilSomethingChanges(): void
    {
        $code = str_replace(['GIVE_UP', 'ASK'], ['$end = time() + 10;', 'if (time() >= $end) { throw new \RuntimeException("late"); }'], self::SCENARIO);
        $report = $this->runCode($code);
        self::assertSame('ok', $report->status, $report->toText());
        self::assertStringContainsString('Whoever waits in a loop', $report->toText());
        self::assertLessThan(100, $report->distinct);
    }

    /** Whoever has the lock dies: the others wait in vain until their time is over. */
    public function testGivesUpWhenNobodyElseCanGoOn(): void
    {
        $code = str_replace(['GIVE_UP', 'ASK'], ['$end = time() + 3;', 'if (time() >= $end) { throw new \RuntimeException("late"); }'], self::SCENARIO);
        $report = $this->runCode($code, ['crashes' => 1]);
        self::assertSame('violation', $report->status, $report->toText());
    }

    /** One that counts gives up although the other only needs a moment, and that is an error to find. */
    public function testTriesThatACounterRunsOut(): void
    {
        $code = str_replace(['GIVE_UP', 'ASK'], ['$tries = 0;', 'if (++$tries === 3) { return; }'], self::SCENARIO);
        self::assertSame('violation', $this->runCode($code)->status);
    }
}
