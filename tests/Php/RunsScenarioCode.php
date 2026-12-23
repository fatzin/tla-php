<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use TlaPhp\Php\Run\World\ScenarioReport;
use TlaPhp\Php\ScenarioRunner;

/** Runs scenarios that a test writes to a project of its own. */
trait RunsScenarioCode
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tla-php-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    /** @param array<string, mixed> $settings */
    private function runCode(string $code, array $settings = [], string $before = ''): ScenarioReport
    {
        file_put_contents("{$this->directory}/S.php", "<?php\nnamespace App;\nuse TlaPhp\\Php\\Model;\nuse TlaPhp\\Php\\Attribute\\{Scenario, Process, Invariant, AtEnd, Eventually, Bind};\n{$before}\n{$code}\n");
        foreach ((new ScenarioRunner("{$this->directory}/S.php", null, $settings, 5_000, null))->run() as $result) {
            if ($result instanceof \Throwable) {
                throw $result;
            }
            return $result;
        }
        self::fail('There is no scenario');
    }

    private function addFile(string $path, string $text): void
    {
        if (!is_dir(dirname("{$this->directory}/{$path}"))) {
            mkdir(dirname("{$this->directory}/{$path}"), 0777, true);
        }
        file_put_contents("{$this->directory}/{$path}", $text);
    }
}
