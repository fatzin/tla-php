<?php

declare(strict_types=1);

namespace TlaPhp\Cli;

/** `tla skill` and `tla docs`: what agents and people read, from the files that come with TLA-PHP. */
final class ManualCommand
{
    private const string ROOT = __DIR__ . '/../..';
    private const string SKILL = self::ROOT . '/skills/tla-php/SKILL.md';

    /**
     * @param resource $stdout
     * @param resource $stderr
     */
    public function __construct(private $stdout, private $stderr)
    {
    }

    /** @param list<string> $arguments */
    public function install(array $arguments): int
    {
        $options = array_values(array_filter($arguments, static fn (string $argument): bool => str_starts_with($argument, '-')));
        $directories = array_values(array_diff($arguments, $options));
        if (array_diff($options, ['--force', '--stdout']) !== [] || count($directories) > 1) {
            return $this->fail('Usage: tla skill [DIR] [--force] [--stdout]');
        }
        $skill = (string) file_get_contents(self::SKILL);
        if (in_array('--stdout', $options, true)) {
            fwrite($this->stdout, $skill);
            return 0;
        }
        $directory = rtrim($directories[0] ?? '.', '/');
        if (!is_dir($directory)) {
            return $this->fail("There is no directory {$directory}.");
        }
        $target = "{$directory}/.claude/skills/tla-php";
        $file = "{$target}/SKILL.md";
        $shown = str_starts_with($file, './') ? substr($file, 2) : $file;
        if (is_file($file)) {
            if (file_get_contents($file) === $skill) {
                fwrite($this->stdout, "{$shown} is up to date.\n");
                return 0;
            }
            if (!in_array('--force', $options, true)) {
                return $this->fail("{$shown} is there already, and different. --force replaces it.");
            }
        }
        if (!is_dir($target) && !@mkdir($target, 0777, true) || @file_put_contents($file, $skill) === false) {
            return $this->fail("Cannot write {$shown}.");
        }
        fwrite($this->stdout, "Wrote {$shown}.\nClaude Code finds it there. For other agents, say in AGENTS.md: before changing code that reads and then writes, run `tla skill --stdout` and follow it.\n");
        return 0;
    }

    /** @param list<string> $arguments */
    public function print(array $arguments): int
    {
        if (count($arguments) > 1 || str_starts_with($arguments[0] ?? '', '-')) {
            return $this->fail('Usage: tla docs [page]');
        }
        $pages = self::findPages();
        if ($arguments === []) {
            fwrite($this->stdout, "Pages, to print with `" . CommandName::get() . " docs <page>`:\n\n");
            foreach ($pages as $page => $file) {
                $title = ltrim(strtok((string) file_get_contents($file), "\n") ?: '', '# ');
                fwrite($this->stdout, '  ' . str_pad($page, 28) . "{$title}\n");
            }
            return 0;
        }
        $page = preg_replace('/\.md$/', '', $arguments[0]);
        $file = $pages[$page] ?? $pages["frameworks/{$page}"] ?? null;
        if ($file === null) {
            return $this->fail("There is no page {$page}. `" . CommandName::get() . " docs` lists them.");
        }
        fwrite($this->stdout, (string) file_get_contents($file));
        return 0;
    }

    /** @return array<string, string> file by name */
    private static function findPages(): array
    {
        $pages = [];
        foreach ([...(glob(self::ROOT . '/docs/*.md') ?: []), ...(glob(self::ROOT . '/docs/frameworks/*.md') ?: [])] as $file) {
            $name = substr($file, strlen(self::ROOT . '/docs/'), -3);
            if ($name !== 'README') {
                $pages[$name] = $file;
            }
        }
        return $pages;
    }

    private function fail(string $message): int
    {
        fwrite($this->stderr, "{$message}\n");
        return 1;
    }
}
