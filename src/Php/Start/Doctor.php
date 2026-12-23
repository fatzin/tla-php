<?php

declare(strict_types=1);

namespace TlaPhp\Php\Start;

use TlaPhp\Cli\CommandName;
use TlaPhp\Error\TlaError;
use TlaPhp\Php\Run\Program;
use TlaPhp\Php\Run\SymfonyContainer;
use TlaPhp\Php\Run\World\Dialect;
use TlaPhp\Php\ScenarioRunner;

/** Looks at a project as `tla php` will see it: its framework, database, queue and tables, what stands in the way, and where to begin. */
final class Doctor
{
    private const array FRAMEWORKS = [
        'laravel/framework' => 'Laravel', 'symfony/framework-bundle' => 'Symfony', 'codeigniter4/framework' => 'CodeIgniter', 'cakephp/cakephp' => 'CakePHP', 'yiisoft/yii2' => 'Yii 2', 'yiisoft/yii-http' => 'Yii 3',
        'laminas/laminas-mvc' => 'Laminas', 'mezzio/mezzio' => 'Mezzio', 'slim/slim' => 'Slim',
    ];
    private const array PACKAGES = ['doctrine/orm' => 'Doctrine ORM', 'api-platform/core' => 'API Platform', 'api-platform/symfony' => 'API Platform', 'symfony/messenger' => 'Messenger', 'symfony/lock' => 'Lock', 'illuminate/database' => 'Eloquent', 'gedmo/doctrine-extensions' => 'Gedmo'];

    private readonly Sources $sources;

    public function __construct(private readonly string $root)
    {
        $this->sources = new Sources($root);
    }

    /** @return array<string, mixed> */
    public function examine(int $limit): array
    {
        [$status, $tables, $notes, $problem] = $this->probe();
        $file = tempnam(sys_get_temp_dir(), 'tla-php-');
        try {
            $program = new Program((string) $file, hasScenario: true, project: $this->root);
            $framework = $this->findPackage($program, self::FRAMEWORKS);
            $packages = [];
            foreach (self::PACKAGES as $package => $name) {
                $version = $program->findVersion($package);
                if ($version !== null) {
                    $packages[$name] = $version;
                }
            }
        } finally {
            unlink((string) $file);
        }
        [$dialect, $from] = Dialect::find($this->root);
        $hints = (new Hints($this->sources, new EffectReader($this->sources)))->find();
        return [
            'project' => $this->root,
            'framework' => $framework,
            'packages' => $packages,
            'php' => json_decode((string) @file_get_contents("{$this->root}/composer.json"), true)['require']['php'] ?? null,
            'database' => ['dialect' => $dialect, 'from' => $from],
            'classes' => count($this->sources->classes),
            'directories' => $this->sources->directories,
            'broken' => $this->sources->broken,
            'container' => ($framework[0] ?? null) === 'Symfony' ? SymfonyContainer::describe($this->root) : null,
            'status' => $status,
            'tables' => $tables,
            'problem' => $problem,
            'notes' => $notes,
            'scenarios' => $this->findScenarios(),
            'hintsFound' => count($hints),
            'hints' => array_map(fn (Hint $hint) => ['class' => $hint->class, 'method' => $hint->method, 'file' => $this->shorten($hint->file), 'line' => $hint->line, 'weight' => $hint->weight, 'reasons' => $hint->reasons, 'command' => $this->getCommand($hint)], array_slice($hints, 0, $limit)),
        ];
    }

    /** @param array<string, string> $names @return array{string, string}|null */
    private function findPackage(Program $program, array $names): ?array
    {
        foreach ($names as $package => $name) {
            $version = $program->findVersion($package);
            if ($version !== null) {
                return [$name, $version];
            }
        }
        return null;
    }

    /**
     * Runs a scenario that does nothing but ask for the tables, which is what every scenario begins with.
     *
     * @return array{string, list<string>, list<string>, ?string} ok or failed, the tables, the notes, and what went wrong
     */
    private function probe(): array
    {
        $directory = sys_get_temp_dir() . '/tla-php-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $file = "{$directory}/Probe.php";
        file_put_contents($file, <<<'PHP'
            <?php
            namespace TlaPhpProbe;
            use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
            use TlaPhp\Php\Model;
            #[Scenario]
            final class Probe
            {
                #[Process] public function look(): void { Model::record('tables', \TlaPhp\op('tables')); }
                #[AtEnd] public function tell(): bool { \TlaPhp\note('tables: ' . implode(',', Model::recorded('tables')[0])); return true; }
            }
            PHP);
        try {
            foreach ((new ScenarioRunner($file, null, [], 100, null, $this->root))->run() as $report) {
                if ($report instanceof TlaError) {
                    return ['failed', [], [], str_replace("{$this->root}/", '', $report->getMessage())];
                }
                $tables = [];
                $notes = [];
                foreach ($report->notes as $note) {
                    if (str_starts_with($note, 'tables: ')) {
                        $tables = array_values(array_filter(explode(',', substr($note, 8))));
                    } elseif (!str_starts_with($note, 'Database: ')) {
                        $notes[] = str_replace("{$this->root}/", '', $note);
                    }
                }
                return [$report->status === 'ok' ? 'ok' : 'failed', $tables, $notes, $report->problem];
            }
            return ['failed', [], [], 'The probe did not run'];
        } finally {
            unlink($file);
            rmdir($directory);
        }
    }

    /** @return list<string> files that have one */
    private function findScenarios(): array
    {
        $found = [];
        foreach (['scenarios', 'tests', ...$this->sources->directories] as $directory) {
            if ($directory === '.' || !is_dir("{$this->root}/{$directory}")) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$this->root}/{$directory}", \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'php' && preg_match('/^#\[(TlaPhp\\\\Php\\\\Attribute\\\\|\\\\TlaPhp\\\\Php\\\\Attribute\\\\)?Scenario\b/m', (string) file_get_contents($file->getPathname())) === 1) {
                    $found[] = $this->shorten($file->getPathname());
                }
            }
        }
        sort($found);
        return array_values(array_unique($found));
    }

    private function shorten(string $file): string
    {
        return str_starts_with($file, "{$this->root}/") ? substr($file, strlen($this->root) + 1) : $file;
    }

    private function getCommand(Hint $hint): string
    {
        $short = substr($hint->class, ($at = strrpos($hint->class, '\\')) === false ? 0 : $at + 1);
        $name = count($this->sources->search($short)) === 1 ? $short : $hint->class;
        return CommandName::get() . " new '{$name}::{$hint->method}'" . (getcwd() === $this->root ? '' : ' --project ' . escapeshellarg($this->root));
    }

    /** @param array<string, mixed> $found */
    public static function toText(array $found): string
    {
        $tla = CommandName::get();
        $row = static fn (string $name, string $value): string => sprintf('  %-11s%s', $name, $value);
        $lines = ["Project {$found['project']}"];
        $packages = array_map(static fn (string $name, string $version) => "{$name} {$version}", array_keys($found['packages']), $found['packages']);
        $lines[] = $row('Framework', $found['framework'] === null ? 'none that is known: requests run through its own files, and the real code of vendor/' : implode(' ', $found['framework']));
        if ($packages !== []) {
            $lines[] = $row('With', implode(', ', $packages));
        }
        $lines[] = $row('Database', ($found['database']['dialect'] === 'postgres' ? 'PostgreSQL' : 'MySQL') . ($found['database']['from'] === null ? ', since nothing says which (--database postgres changes it)' : ", as {$found['database']['from']} says"));
        $lines[] = $row('Code', "{$found['classes']} classes in " . implode(', ', $found['directories']));
        $tables = count($found['tables']);
        $lines[] = $row('Tables', match (true) {
            $found['status'] !== 'ok' => 'could not be read, see below',
            $tables === 0 => 'none found in migrations or entities: a scenario declares them with Model::table()',
            default => "{$tables}: " . implode(', ', array_slice($found['tables'], 0, 6)) . ($tables > 6 ? ', ...' : ''),
        });
        if ($found['container'] !== null) {
            $lines[] = $row('Container', $found['container']);
        }
        $lines[] = $row('Scenarios', $found['scenarios'] === [] ? 'none yet' : count($found['scenarios']) . ': ' . implode(', ', array_slice($found['scenarios'], 0, 4)) . (count($found['scenarios']) > 4 ? ', ...' : ''));
        if ($found['problem'] !== null) {
            array_push($lines, '', 'No scenario can run in this project yet:', "  {$found['problem']}");
        }
        if ($found['broken'] !== []) {
            array_push($lines, '', 'Files that do not parse:', ...array_map(static fn (string $file) => "  {$file}", $found['broken']));
        }
        if ($found['notes'] !== []) {
            array_push($lines, '', 'What every scenario here will note:', ...array_map(static fn (string $note) => '  ' . (strlen($note) > 300 ? substr($note, 0, 297) . '...' : $note), $found['notes']));
        }
        if ($found['status'] === 'ok' && !str_starts_with((string) $found['container'], 'not built')) {
            array_push($lines, '', "`{$tla} routes` lists what the application answers to, and `{$tla} new` starts a scenario for any of those requests.");
        }
        if ($found['hints'] === []) {
            array_push($lines, '', "Nothing stands out as depending on the order of two processes. `{$tla} new Class::method` starts a scenario for any method.");
        } else {
            array_push($lines, '', "Where to look first ({$found['hintsFound']} found" . ($found['hintsFound'] > count($found['hints']) ? ', --all shows them' : '') . '). These are guesses from the text of the code, not errors that were found:');
            foreach ($found['hints'] as $index => $hint) {
                array_push($lines, '', sprintf('%3d. %s::%s()', $index + 1, $hint['class'], $hint['method']), "     {$hint['file']}:{$hint['line']}");
                foreach ($hint['reasons'] as $reason) {
                    $lines[] = "     - {$reason['text']}";
                }
                $lines[] = "     {$hint['command']}";
            }
        }
        return implode("\n", $lines) . "\n";
    }
}
