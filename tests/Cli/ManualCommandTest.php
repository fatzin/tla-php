<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Cli;

use PHPUnit\Framework\TestCase;
use TlaPhp\Cli\Application;

final class ManualCommandTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tla-skill-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        @unlink("{$this->directory}/.claude/skills/tla-php/SKILL.md");
        foreach (['/.claude/skills/tla-php', '/.claude/skills', '/.claude', ''] as $directory) {
            @rmdir($this->directory . $directory);
        }
    }

    public function testTheSkillIsInstalledAndAChangedOneIsKept(): void
    {
        $file = "{$this->directory}/.claude/skills/tla-php/SKILL.md";
        [$exit, $out] = self::tla('skill', $this->directory);
        self::assertSame(0, $exit);
        self::assertStringContainsString("Wrote {$file}", $out);
        self::assertStringStartsWith("---\nname: tla-php\n", (string) file_get_contents($file));
        self::assertStringContainsString('is up to date', self::tla('skill', $this->directory)[1]);

        file_put_contents($file, 'mine');
        [$exit, , $error] = self::tla('skill', $this->directory);
        self::assertSame(1, $exit);
        self::assertStringContainsString('--force replaces it', $error);
        self::assertStringEqualsFile($file, 'mine');
        self::assertSame(0, self::tla('skill', $this->directory, '--force')[0]);
        self::assertStringNotEqualsFile($file, 'mine');
    }

    public function testTheSkillIsPrintedForOtherAgents(): void
    {
        self::assertSame([0, file_get_contents(__DIR__ . '/../../skills/tla-php/SKILL.md'), ''], self::tla('skill', '--stdout'));
        self::assertSame(1, self::tla('skill', '--nope')[0]);
        self::assertSame(1, self::tla('skill', "{$this->directory}/nowhere")[0]);
    }

    public function testThePagesOfTheManual(): void
    {
        $list = self::tla('docs')[1];
        foreach (['getting-started', 'common-bugs', 'frameworks/laravel'] as $page) {
            self::assertMatchesRegularExpression('#^  ' . $page . ' +\S#m', $list);
            self::assertStringStartsWith('# ', self::tla('docs', $page)[1]);
        }
        self::assertSame(self::tla('docs', 'frameworks/symfony'), self::tla('docs', 'symfony'));
        self::assertSame([1, '', "There is no page ../README. `tla docs` lists them.\n"], self::tla('docs', '../README'));
    }

    public function testEveryCommandHasHelp(): void
    {
        self::assertSame([0, self::tla('--help')[1], ''], self::tla('php', '--help'));
    }

    /** @return array{int, string, string} */
    private static function tla(string ...$arguments): array
    {
        [$out, $errors] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
        $exit = (new Application($out, $errors))->run($arguments);
        return [$exit, (string) stream_get_contents($out, offset: 0), (string) stream_get_contents($errors, offset: 0)];
    }
}
