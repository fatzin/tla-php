<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use TlaPhp\Php\ScenarioRunner;
use TlaPhp\Scripts\PlainAnswers;

require_once __DIR__ . '/../../scripts/lib/PlainAnswers.php';

/** Runs what a file of cases says to an application, and compares it with what PHP answered. */
trait AsksPages
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/tla-php-' . bin2hex(random_bytes(6)) . '.php';
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
        // The states of a search and the code of an application refer to each other, and there are many of them in one process.
        gc_collect_cycles();
        gc_mem_caches();
    }

    /** @param list<string> $tables */
    private function checkAnswers(string $app, string $cases, string $answers, string $name, array $tables): void
    {
        $case = PlainAnswers::readCases($cases, basename(dirname($answers)))[$name];
        $rows = var_export(require "{$cases}/rows.php", true);
        $known = PlainAnswers::read($answers)[$name];
        $schema = realpath("{$cases}/schema.sql");
        $list = var_export($tables, true);
        $text = $this->runScenario($app, <<<PHP
            function say(Answer|Output \$answer): void
            {
                Model::record('answers', \$answer instanceof Output ? [\$answer->code, \$answer->text, []] : [\$answer->status, \$answer->body, \$answer->headers]);
            }
            #[Scenario] final class OneCase
            {
                public function setUp(): void
                {
                    Model::schema('{$schema}');
                    foreach ({$rows} as [\$table, \$row]) {
                        Model::insert(\$table, \$row);
                    }
                }
                #[Process] public function client(App \$app): void
                {
                    {$case}
                }
                #[AtEnd] public function isKnown(): bool
                {
                    \$rows = [];
                    foreach ({$list} as \$table) {
                        \$rows[\$table] = array_map(fn (\$row) => array_map(fn (\$value) => \$value === null ? null : (string) \$value, \$row), Model::rows(\$table));
                    }
                    throw new \\LogicException('<<<' . json_encode(['answers' => Model::recorded('answers'), 'rows' => \$rows]) . '>>>');
                }
            }
            PHP);
        self::assertSame(1, preg_match('/<<<(.*)>>>/s', $text, $match), $text);
        $actual = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
        $actual['answers'] = array_map(PlainAnswers::normalize(...), $actual['answers']);
        foreach ($actual['rows'] as $table => $list) {
            foreach ($list as $index => $row) {
                $actual['rows'][$table][$index] = array_map(static fn (?string $value) => $value === null ? null : PlainAnswers::clean($value), $row);
            }
        }
        self::assertSame($known, $actual);
    }

    private function runScenario(string $app, string $code): string
    {
        file_put_contents($this->file, "<?php\nuse TlaPhp\\Php\\{Answer, App, Model, Output};\nuse TlaPhp\\Php\\Attribute\\{AtEnd, Invariant, Process, Scenario};\n{$code}\n");
        $results = iterator_to_array((new ScenarioRunner($this->file, null, ['database' => 'mysql'], 20_000, null, $app))->run(), false);
        self::assertCount(1, $results);
        return $results[0] instanceof \Throwable ? $results[0]->getMessage() : $results[0]->toText();
    }
}
