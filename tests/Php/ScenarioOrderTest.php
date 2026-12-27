<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Without any rule, a scenario must end as if one process came after the other. */
final class ScenarioOrderTest extends TestCase
{
    use RunsScenarioCode;

    private const string SETUP = "public function setUp(): void {
            Model::table('stock', ['id' => 'integer', 'left' => 'integer', 'version' => 'integer']);
            Model::table('sales', ['id' => 'integer', 'who' => 'string', 'at' => '?string', 'parent_id' => '?integer'], unique: [['who']]);
            Model::insert('stock', ['id' => 1, 'left' => 1, 'version' => 0]);
        }
        private function db(): \\PDO { return new \\PDO('mysql:host=db', '', '', [\\PDO::ATTR_ERRMODE => \\PDO::ERRMODE_EXCEPTION]); }";

    private static function wrap(string $body, string $settings = '', string $more = ''): string
    {
        return "#[Scenario({$settings})] class S { " . self::SETUP . " #[Process(times: 2)] public function buy(): void { \$db = \$this->db(); {$body} } {$more} }";
    }

    /** @return iterable<string, array{string, bool}> code, and whether every order ends like a serial one */
    public static function provideBodies(): iterable
    {
        $read = "\$left = (int) \$db->query('SELECT `left` FROM stock WHERE id = 1')->fetchColumn();";
        yield 'a lost update that writes the same value' => ["{$read} \$db->exec('UPDATE stock SET `left` = ' . (\$left + 1) . ' WHERE id = 1');", false];
        yield 'an update in one step' => ["\$db->exec('UPDATE stock SET `left` = `left` + 1 WHERE id = 1');", true];
        yield 'check, then act' => ["{$read} if (\$left > 0) { \$db->exec('UPDATE stock SET `left` = 0 WHERE id = 1'); Model::record('sold'); }", false];
        yield 'check and act in one step' => ["if (\$db->exec('UPDATE stock SET `left` = `left` - 1 WHERE id = 1 AND `left` > 0') === 1) { Model::record('sold'); }", true];
        yield 'with a lock' => ["\$db->beginTransaction(); \$left = (int) \$db->query('SELECT `left` FROM stock WHERE id = 1 FOR UPDATE')->fetchColumn(); \$db->exec('UPDATE stock SET `left` = ' . (\$left + 1) . ' WHERE id = 1'); \$db->commit();", true];
        yield 'a version, and whoever is late gives up' => ["\$row = \$db->query('SELECT * FROM stock WHERE id = 1')->fetch(\\PDO::FETCH_ASSOC); \$db->exec('UPDATE stock SET `left` = ' . (\$row['left'] + 1) . ', version = version + 1 WHERE id = 1 AND version = ' . \$row['version']);", true];
        yield 'new rows with other numbers and moments' => ["static \$n = 0; \$db->prepare('INSERT INTO sales (who, at) VALUES (?, ?)')->execute([bin2hex(random_bytes(16)), date('Y-m-d H:i:s')]); \$id = (int) \$db->lastInsertId(); sleep(5); \$db->prepare('INSERT INTO sales (who, at, parent_id) VALUES (?, ?, ?)')->execute([bin2hex(random_bytes(16)), date('Y-m-d H:i:s'), \$id]);", true];
        yield 'refused by a unique key' => ["if (\$db->query(\"SELECT COUNT(*) FROM sales WHERE who = 'ana'\")->fetchColumn() == 0) { \$db->exec(\"INSERT INTO sales (who) VALUES ('ana')\"); }", true];
        yield 'one of the two is rolled back' => ["\$db->beginTransaction(); \$db->exec('UPDATE stock SET `left` = `left` + 1 WHERE id = 1'); \$db->rollBack();", true];
    }

    #[DataProvider('provideBodies')]
    public function testEndsLikeOneAfterTheOther(string $body, bool $isSerial): void
    {
        $report = $this->runCode(self::wrap($body));
        self::assertSame($isSerial ? 0 : 12, $report->exitCode, $report->toText());
        self::assertStringContainsString($isSerial ? 'holds: every order ends as if one process came after the other' : 'One after the other, they end', $report->toText());
        self::assertSame($isSerial, $report->serialEndings === []);
    }

    /** A row that was there may have the number of a new one in another table, and is not taken for it. */
    public function testTheNumbersOfNewRowsMayBeThoseOfOldOnesElsewhere(): void
    {
        $report = $this->runCode("#[Scenario] class S { " . self::SETUP . "
            private function add(string \$who): void { foreach ([1, 2] as \$n) { \$this->db()->exec(\"INSERT INTO sales (who) VALUES ('{\$who}{\$n}')\"); } }
            #[Process] public function ana(): void { \$this->add('ana'); }
            #[Process] public function bob(): void { \$this->add('bob'); } }");
        self::assertSame(0, $report->exitCode, $report->toText());
    }

    private const string LOST = "\$left = (int) \$db->query('SELECT `left` FROM stock WHERE id = 1')->fetchColumn(); \$db->exec('UPDATE stock SET `left` = ' . (\$left + 1) . ' WHERE id = 1');";

    public function testIsOnlyTellingWhenTheScenarioHasARule(): void
    {
        $code = self::wrap(self::LOST, '', '#[AtEnd] public function ok(): bool { return true; }');
        $report = $this->runCode($code);
        self::assertSame(0, $report->exitCode);
        self::assertStringContainsString('WARNING: what the scenario checks holds, but', $report->toText());
        self::assertSame(12, $this->runCode($code, ['serial' => true])->exitCode);
    }

    public function testCanBeTurnedOff(): void
    {
        $report = $this->runCode(self::wrap(self::LOST, 'serial: false'));
        self::assertSame(0, $report->exitCode);
        self::assertStringContainsString('only PHP errors were looked for', $report->toText());
        self::assertStringNotContainsString('WARNING', $report->toText());
    }

    public function testTellsOfExceptionsThatOnlyComeFromOverlapping(): void
    {
        $insert = "\$db->exec(\"INSERT INTO sales (who) VALUES ('ana')\");";
        $checked = $this->runCode(self::wrap("if (\$db->query(\"SELECT COUNT(*) FROM sales WHERE who = 'ana'\")->fetchColumn() == 0) { {$insert} }"));
        self::assertStringContainsString('Only when they overlap, and never one after the other, processes end with PDOException', $checked->toText());
        self::assertStringNotContainsString('Only when they overlap', $this->runCode(self::wrap($insert))->toText());
    }

    public function testAnExceptionOfAProcessThatNothingCanComeBetweenIsNoOverlap(): void
    {
        $report = $this->runCode("#[Scenario] class S { #[Process] public function fail(): void { throw new \\RuntimeException('no setup'); } #[AtEnd] public function fine(): bool { return true; } }");
        self::assertStringContainsString('fail: RuntimeException: no setup', $report->toText());
        self::assertStringNotContainsString('Only when they overlap', $report->toText());
    }

    public function testComparesTheCacheAndNotWhetherItIsFilled(): void
    {
        $scenario = static fn (string $body) => "#[Scenario] class S { #[Process(times: 2)] public function count(): void { \$redis = new \\Redis(); \$redis->connect('redis'); {$body} } }";
        $lost = $this->runCode($scenario("\$redis->set('visits', (int) \$redis->get('visits') + 1);"));
        self::assertSame(12, $lost->exitCode, $lost->toText());
        self::assertStringContainsString('they never leave this: ', (string) $lost->problem);
        $right = $this->runCode($scenario("\$redis->incr('visits');"));
        self::assertSame(0, $right->exitCode, $right->toText());
    }

    public function testACrashIsNoOverlap(): void
    {
        $body = "\$db->exec('UPDATE stock SET `left` = `left` - 1 WHERE id = 1'); \$db->exec('INSERT INTO sales (who) VALUES (UUID())');";
        $report = $this->runCode(self::wrap(str_replace('UUID()', "'\" . bin2hex(random_bytes(16)) . \"'", str_replace("'INSERT INTO sales (who) VALUES (UUID())'", '"INSERT INTO sales (who) VALUES (UUID())"', $body)), 'crashes: 1'));
        self::assertSame(0, $report->exitCode, $report->toText());
    }

    /** Two processes that look with Model::recorded() before they act: the race is only there when others can come in between. */
    public function testSaysThatLookingAtTheModelIsNoStep(): void
    {
        $body = "STEP if (Model::recorded('sold') === []) { STEP Model::record('sold'); }";
        $silent = $this->runCode(self::wrap(str_replace('STEP', '', $body)));
        self::assertSame(0, $silent->exitCode, $silent->toText());
        self::assertStringContainsString('Model::recorded() in a process is no step', $silent->toText());
        self::assertSame(12, $this->runCode(self::wrap(str_replace('STEP', "Model::step('sells');", $body)))->exitCode);
        self::assertStringNotContainsString('is no step', $this->runCode(self::wrap("Model::record('sold');"))->toText());
    }

    public function testDoesNotClaimWhatItCouldNotCompare(): void
    {
        $many = str_repeat("\$db->query('SELECT * FROM stock WHERE id = 1'); ", 4);
        $report = $this->runCode(self::wrap($many . 'if (random_int(0, 1) === 1) { return; }' . $many));
        self::assertContains($report->exitCode, [0, 2], $report->toText());
        self::assertSame($report->exitCode === 0, str_contains($report->toText(), 'holds:'));
    }
}
