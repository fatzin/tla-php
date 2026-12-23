<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Scripts;

use PHPUnit\Framework\TestCase;
use TlaPhp\Scripts\Phpt;

require_once __DIR__ . '/../../scripts/lib/phpt.php';

/** scripts/check-phpt.php tells apart what is right, wrong, refused, stopped and not applicable. */
final class CheckPhptTest extends TestCase
{
    private const string DIRECTORY = __DIR__ . '/../fixtures/phpt';

    public function testTellsTheVerdictsApart(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'phpt');
        $output = $this->start("--jobs=2 --json={$file}", $exitCode);
        $results = json_decode((string) file_get_contents($file), true);
        unlink($file);
        self::assertSame(0, $exitCode, $output);
        self::assertSame([
            'Zend/tests/another-system.phpt' => 'not applicable',
            'Zend/tests/answer.phpt' => 'passed',
            'Zend/tests/body.phpt' => PHP_VERSION_ID < 80400 ? 'not applicable' : 'passed',
            'Zend/tests/fatal.phpt' => 'passed',
            'Zend/tests/headers.phpt' => 'passed',
            'Zend/tests/input-encoding.phpt' => 'passed',
            'Zend/tests/input-limit.phpt' => 'passed',
            'Zend/tests/input-lost.phpt' => 'passed',
            'Zend/tests/mail.phpt' => 'passed',
            'Zend/tests/memory-lists.phpt' => 'passed',
            'Zend/tests/memory.phpt' => 'passed',
            'Zend/tests/passed.phpt' => 'passed',
            'Zend/tests/refused.phpt' => 'refused',
            'Zend/tests/settings-refused.phpt' => 'passed',
            'Zend/tests/settings.phpt' => 'passed',
            'Zend/tests/unexpected-warning.phpt' => 'wrong',
            'Zend/tests/warning.phpt' => 'passed',
            'Zend/tests/wrong-before-refusal.phpt' => 'wrong',
            'Zend/tests/wrong.phpt' => 'wrong',
        ], array_map(static fn (array $result) => $result[0], $results));
        self::assertMatchesRegularExpression(PHP_VERSION_ID < 80400 ? '/^all +19 +13 +3 +1 +0 +2 +68\.4 %$/m' : '/^all +19 +14 +3 +1 +0 +1 +73\.7 %$/m', $output);
    }

    public function testComparesWithWhatTheRealPhpPasses(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'phpt');
        file_put_contents($file, "PASSED\t/src/Zend/tests/passed.phpt\nPASSED\t/src/Zend/tests/wrong.phpt\nSKIPPED\t/src/Zend/tests/answer.phpt\n");
        $output = $this->start("--jobs=3 --filter='/(passed|wrong|answer)[.]phpt' --real={$file}", $exitCode);
        unlink($file);
        self::assertSame(0, $exitCode, $output);
        self::assertMatchesRegularExpression('/^all +3 +2 +1 +0 +0 +0 +66\.7 % +2 +1 +50\.0 %$/m', $output);
    }

    public function testFailsForAWrongAnswerWhenStrict(): void
    {
        $this->start('--strict --filter=wrong', $exitCode);
        self::assertSame(1, $exitCode);
        $this->start('--strict --filter=passed', $exitCode);
        self::assertSame(0, $exitCode);
    }

    /** The interpreter never calls them; if it ever did, the host would still refuse. */
    public function testTheHostCannotStartPrograms(): void
    {
        $settings = Phpt::getSafeSettings([]);
        $disabled = explode(',', substr((string) array_values(preg_grep('/^disable_functions=/', $settings) ?: [])[0], strlen('disable_functions=')));
        foreach (['dl', 'exec', 'shell_exec', 'system', 'passthru', 'popen', 'proc_open', 'mail', 'fsockopen', 'stream_socket_client', 'posix_kill', 'posix_setuid', 'pcntl_fork', 'pcntl_exec', 'curl_exec'] as $function) {
            if (function_exists($function)) {
                self::assertContains($function, $disabled);
            }
        }
    }

    private function start(string $options, ?int &$exitCode): string
    {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../../scripts/check-phpt.php') . ' ' . escapeshellarg(self::DIRECTORY) . " {$options} 2>&1", $lines, $exitCode);
        return implode("\n", $lines);
    }
}
