<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use TlaPhp\Php\Run\Program;
use TlaPhp\Php\Run\World\Explorer;
use TlaPhp\Php\ScenarioRunner;
use TlaPhp\Scripts\PlainAnswers;

require_once __DIR__ . '/../../scripts/lib/PlainAnswers.php';

/** Runs what a file of cases says to an application, and compares it with what PHP answered. */
trait AsksPages
{
    private const string START = "<?php\nuse TlaPhp\\Php\\{Answer, App, Model, Output};\nuse TlaPhp\\Php\\Attribute\\{AtEnd, Invariant, Process, Scenario};\n";

    private string $file;
    /** @var array{string, Program}|null the application that the last case asked, and what was read of it */
    private static ?array $known = null;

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

    public static function tearDownAfterClass(): void
    {
        self::$known = null;
    }

    /** @param list<string> $tables */
    private function checkAnswers(string $app, string $cases, string $answers, string $name, array $tables): void
    {
        $known = PlainAnswers::read($answers)[$name];
        if ((self::$known[0] ?? null) !== $app) {
            self::$known = null;
            $code = $this->writeCases($cases, PlainAnswers::readCases($cases, basename(dirname($answers))), $tables);
            file_put_contents($this->file, self::START . $code);
            self::$known = [$app, new Program($this->file, hasScenario: true, project: $app)];
        }
        $program = self::$known[1];
        $text = (new Explorer($program, $program->find('Case_' . $name) ?? throw new \LogicException("No case {$name}"), ['database' => 'mysql'], 20_000))->run()->toText();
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

    /**
     * A scenario for each case. All are in one file, as reading the code of a framework takes longer than most cases.
     *
     * @param array<string, string> $cases
     * @param list<string> $tables
     */
    private function writeCases(string $directory, array $cases, array $tables): string
    {
        $rows = var_export(require "{$directory}/rows.php", true);
        $schema = realpath("{$directory}/schema.sql");
        $list = var_export($tables, true);
        $code = <<<PHP
            function say(Answer|Output \$answer): void
            {
                Model::record('answers', \$answer instanceof Output ? [\$answer->code, \$answer->text, []] : [\$answer->status, \$answer->body, \$answer->headers]);
            }
            trait Shop
            {
                public function setUp(): void
                {
                    Model::schema('{$schema}');
                    foreach ({$rows} as [\$table, \$row]) {
                        Model::insert(\$table, \$row);
                    }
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

            PHP;
        foreach ($cases as $name => $case) {
            $code .= "#[Scenario] final class Case_{$name} { use Shop; #[Process] public function client(App \$app): void {\n{$case}\n} }\n";
        }
        return $code;
    }

    private function runScenario(string $app, string $code): string
    {
        $texts = $this->runScenarios($app, $code);
        self::assertCount(1, $texts);
        return reset($texts);
    }

    /** @return array<string, string> what each class says */
    private function runScenarios(string $app, string $code): array
    {
        self::$known = null;
        file_put_contents($this->file, self::START . $code . "\n");
        $results = iterator_to_array((new ScenarioRunner($this->file, null, ['database' => 'mysql'], 20_000, null, $app))->run());
        return array_map(static fn ($result) => $result instanceof \Throwable ? $result->getMessage() : $result->toText(), $results);
    }
}
