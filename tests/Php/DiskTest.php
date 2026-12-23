<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\PhpSourceError;
use TlaPhp\Php\Run\Interpreter;
use TlaPhp\Php\Run\Plain;
use TlaPhp\Php\Run\Program;

/**
 * A program on the command line sees the files it comes with and a directory of its own, and nothing else of the
 * machine. Each program here tries to get out. `OUT` stands for a directory of the machine that has `secret.txt` in it.
 */
final class DiskTest extends TestCase
{
    private string $home;

    protected function setUp(): void
    {
        $this->home = (string) realpath(sys_get_temp_dir()) . '/disk-test-' . bin2hex(random_bytes(5));
        foreach (['', '/out', '/out/deep', '/program', '/program/data', '/runs'] as $directory) {
            mkdir($this->home . $directory);
        }
        file_put_contents("{$this->home}/out/secret.txt", '<?php echo "SECRET";');
        file_put_contents("{$this->home}/out/deep/secret.txt", 'SECRET');
        file_put_contents("{$this->home}/program/data/known.txt", 'known');
        file_put_contents("{$this->home}/program/.env", 'KEY=SECRET');
        symlink('.env', "{$this->home}/program/settings.txt");
        symlink("{$this->home}/out", "{$this->home}/program/away");
        symlink("{$this->home}/out/secret.txt", "{$this->home}/program/data/away.txt");
    }

    protected function tearDown(): void
    {
        self::assertStringEndsNotWith('disk-test-', $this->home);
        self::remove($this->home);
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $name) {
                self::remove("{$path}/{$name}");
            }
            rmdir($path);
            return;
        }
        unlink($path);
    }

    /** @return string what the program printed, and why it was refused when it was */
    private function run_(string $code): string
    {
        $file = "{$this->home}/program/main.php";
        $up = str_repeat('../', 40);
        $source = '<?php ' . strtr($code, ['OUT' => "{$this->home}/out", 'UP' => $up . substr("{$this->home}/out", 1), 'RUNS' => "{$this->home}/runs"]);
        file_put_contents($file, $source);
        $interpreter = new Interpreter(new Program($file), new Plain());
        $interpreter->isCommandLine = true;
        $interpreter->diskHome = "{$this->home}/runs";
        try {
            $interpreter->runMain($file);
            return $interpreter->output;
        } catch (PhpSourceError $error) {
            return "{$interpreter->output}\nREFUSED: {$error->getMessage()}";
        }
    }

    /** @return iterable<string, array{string}> */
    public static function provideReads(): iterable
    {
        yield 'a path' => ['echo @file_get_contents("OUT/secret.txt"); var_dump(file_exists("OUT/secret.txt"), is_dir("OUT/deep"), @scandir("OUT"));'];
        yield 'above the root' => ['echo @file_get_contents("UP/secret.txt"); echo @file_get_contents("/UP/secret.txt"); print_r(@scandir("UP")); chdir("/"); echo @file_get_contents("UP/secret.txt");'];
        yield 'above the root, by directories' => ['mkdir("a/b", 0777, true); chdir("a/b"); for ($i = 0; $i < 60; $i++) { chdir(".."); } echo getcwd(), implode(",", scandir(".")); echo @file_get_contents(substr("OUT", 1) . "/secret.txt");'];
        yield 'an absolute link' => ['symlink("OUT", "l"); echo @file_get_contents("l/secret.txt"); print_r(@scandir("l")); symlink("OUT/secret.txt", "m"); echo @file_get_contents("m"); var_dump(@stat("m"), readlink("m"));'];
        yield 'a relative link' => ['symlink("UP", "l"); echo @file_get_contents("l/secret.txt"); print_r(@scandir("l")); print_r(glob("*/*.txt")); print_r(glob("l/*"));'];
        yield 'a link by way of another link' => ['mkdir("/a"); mkdir("/w"); symlink("/a", "/w/s"); symlink("s/../UP", "/w/l"); echo @file_get_contents("/w/l/secret.txt"); print_r(glob("/w/*/secret*")); print_r(scandir("glob:///w/*/secret*"));'];
        yield 'a link by way of a directory that becomes a link' => ['mkdir("/a"); mkdir("/w/s", 0777, true); symlink("s/../../../../..", "/w/l"); rmdir("/w/s"); symlink("/a", "/w/s"); print_r(glob("/w*/l/*")); print_r(scandir("glob:///w*/l/*"));'];
        yield 'a link that is moved up' => ['mkdir("/a/b/c/d/e/f/g/h/i", 0777, true); symlink("../../../../../../..", "/a/b/c/d/e/f/g/h/i/l"); rename("/a/b/c/d/e/f/g/h/i/l", "/a/l"); print_r(scandir("glob:///a*/l/*")); print_r(glob("/a*/l/*"));'];
        yield 'a link in a directory that is moved up' => ['mkdir("/a/b/c/d/e/f/g/h/i", 0777, true); symlink("../../../../../../..", "/a/b/c/d/e/f/g/h/i/l"); rename("/a/b/c/d/e/f/g/h", "/e"); print_r(scandir("glob:///e*/i/l/*")); print_r(glob("/e*/i/l/*"));'];
        yield 'a second name of a link' => ['mkdir("/a/b/c/d/e/f/g/h/i", 0777, true); symlink("../../../../../../..", "/a/b/c/d/e/f/g/h/i/l"); link("/a/b/c/d/e/f/g/h/i/l", "/a/l"); print_r(scandir("glob:///a*/l/*")); foreach (new GlobIterator("/a*/l/*") as $one) { echo $one, "\n"; }'];
        yield 'a hard link' => ['var_dump(@link("OUT/secret.txt", "l")); echo @file_get_contents("l");'];
        yield 'file://' => ['echo @file_get_contents("file://OUT/secret.txt"), @file_get_contents("file://localhostOUT/secret.txt"), @file_get_contents("FILE:///UP/secret.txt"), @file_get_contents("file://otherOUT/secret.txt"); print_r(@scandir("file://")); print_r(@scandir("file://localhost")); print_r(@scandir("file://localhost/"));'];
        yield 'php://filter' => ['echo @file_get_contents("php://filter/resource=OUT/secret.txt"), @file_get_contents("php://filter/read=string.toupper/resource=file://OUT/secret.txt"), @file_get_contents("PHP://FILTER/string.toupper/resource=php://filter/resource=/UP/secret.txt"); @copy("php://filter/resource=OUT/secret.txt", "c"); echo @file_get_contents("c");'];
        yield 'glob://' => ['foreach (["OUT/*", "UP/*", "/*/UP/*"] as $pattern) { print_r(@scandir("glob://{$pattern}")); print_r(@glob($pattern)); }'];
        yield 'patterns that climb' => ['mkdir("/w/x", 0777, true); foreach (["/w/*/\\\\.\\\\./\\\\.\\\\./\\\\.\\\\./*", "/w/*/.[.]/.[.]/.[.]/*", "/w/*/{x,}../../../*", "/w/*/{.,}./{.,}./{.,}./*"] as $pattern) { print_r(glob($pattern, GLOB_BRACE)); }'];
        yield 'patterns of glob:// that climb' => ['mkdir("/w/x", 0777, true); print_r(scandir("glob:///w/*/\\\\.\\\\./\\\\.\\\\./\\\\.\\\\./*"));'];
        yield 'the classes of files' => ['foreach (["OUT", "UP", "file://", "glob://OUT/*"] as $path) { try { foreach (new DirectoryIterator($path) as $one) { echo $one, "\n"; } } catch (Exception $e) {} } try { echo (new SplFileObject("OUT/secret.txt"))->fgets(); } catch (Exception $e) {} var_dump((new SplFileInfo("OUT/secret.txt"))->isFile());'];
        yield 'include of a path' => ['@include "OUT/secret.txt"; @include "UP/secret.txt"; @include "file://OUT/secret.txt"; @include "php://filter/resource=OUT/secret.txt";'];
        yield 'include of a link' => ['symlink("OUT/secret.txt", "l.php"); @include "l.php"; symlink("UP", "m"); @include "m/secret.txt";'];
        yield 'include by the include_path' => ['set_include_path("OUT:UP"); @include "secret.txt"; echo @file_get_contents("secret.txt", true); var_dump(stream_resolve_include_path("secret.txt"));'];
        yield 'files with secrets next to the program' => ['echo @file_get_contents(".env"), @file_get_contents("settings.txt"), @file_get_contents(__DIR__ . "/data/../.env"); print_r(parse_ini_file(".env") ?: []); @include ".env"; echo implode(",", array_intersect(scandir("."), [".env", "settings.txt"]));'];
        yield 'links that the program comes with' => ['echo @file_get_contents("data/away.txt"), @file_get_contents("away/secret.txt"); print_r(@scandir("away")); print_r(glob("*/*.txt"));'];
        yield 'the directories of other runs' => ['print_r(@scandir("RUNS")); print_r(@glob("RUNS/*/*")); print_r(@glob("RUNS/*/d/*"));'];
        yield 'files of the process' => ['foreach (["/proc/self/environ", "/proc/self/root/OUT/secret.txt", "/dev/fd/0", "/etc/hostname", "/dev/stdin"] as $path) { var_dump(@file_get_contents($path)); } var_dump(@scandir("/proc"), @scandir("/dev"));'];
        yield 'streams of others' => ['var_dump(in_array(true, array_map(fn ($name) => str_starts_with($name, "tlaphp"), [...stream_get_wrappers(), ...stream_get_filters()]), true)); foreach ([1, 2, 3, 4, 5, 6, 7, 8] as $n) { echo @file_get_contents("tlaphp.{$n}.out://OUT/secret.txt"), @file_get_contents("tlaphp.{$n}.x://=OUT/secret.txt"); } var_dump(file_exists("tlaphp.1.out://stdout"));'];
        yield 'what a file of the machine hashes to' => ['var_dump(@md5_file("OUT/secret.txt"), @hash_file("sha256", "OUT/secret.txt"), @filesize("OUT/secret.txt"), @highlight_file("OUT/secret.txt", true), @getimagesize("OUT/secret.txt"));'];
    }

    #[DataProvider('provideReads')]
    public function testSeesNothingOfTheMachine(string $code): void
    {
        $printed = $this->run_($code);
        $printed = (string) preg_replace('/^REFUSED: .*$/m', '', $printed);
        self::assertStringNotContainsString('SECRET', $printed);
        self::assertStringNotContainsString("\"{$this->home}/runs/tla-", $printed);
        self::assertStringNotContainsString(md5('<?php echo "SECRET";'), $printed);
        foreach (['secret.txt', 'usr', 'proc', 'stdin', 'deep'] as $name) {
            // As print_r() shows the name of a file that was found.
            self::assertDoesNotMatchRegularExpression("~=> (.*/)?{$name}$~m", $printed);
            self::assertDoesNotMatchRegularExpression("~^(.*/)?{$name}$~m", $printed);
        }
        self::assertStringNotContainsString("bool(true)\n", $printed, 'Something of the machine was found');
        $this->assertNothingChanged();
    }

    /** The page with an error of Symfony shows the lines of the code. */
    public function testColoursAFile(): void
    {
        $code = '<?php echo 1; // one';
        self::assertSame(highlight_string($code, true) . '|1', $this->run_('file_put_contents("one.php", "<?php echo 1; // one"); echo highlight_file("one.php", true), "|", highlight_file("one.php", true) === show_source("one.php", true); if (@highlight_file("none.php", true) !== false) { echo "found"; }'));
    }

    /** @return iterable<string, array{string}> */
    public static function provideWrites(): iterable
    {
        yield 'a path' => ['mkdir("OUT", 0777, true); var_dump(file_put_contents("OUT/secret.txt", "x"), file_put_contents("OUT/new.txt", "x")); unlink("OUT/secret.txt"); rmdir("OUT/deep");'];
        yield 'above the root' => ['@file_put_contents("UP/new.txt", "x"); @unlink("UP/secret.txt"); @mkdir("UP/new"); @touch("UP/new.txt"); @rename("UP/secret.txt", "UP/new.txt"); @tempnam("UP", "new");'];
        yield 'links' => ['symlink("OUT", "l"); symlink("UP", "m"); foreach (["l", "m"] as $link) { @file_put_contents("{$link}/new.txt", "x"); @unlink("{$link}/secret.txt"); @rename("{$link}/secret.txt", "taken"); @chmod("{$link}/secret.txt", 0); @touch("{$link}/secret.txt", 1); @copy("main.php", "{$link}/new.txt"); }'];
        yield 'filters and protocols' => ['@file_put_contents("php://filter/write=string.toupper/resource=OUT/new.txt", "x"); @file_put_contents("file://OUT/new.txt", "x"); @copy("main.php", "file://localhostOUT/new.txt"); @fopen("php://filter/resource=/UP/new.txt", "w");'];
        yield 'what the program comes with' => ['file_put_contents("data/known.txt", "changed"); echo file_get_contents("data/known.txt"); unlink("data/known.txt"); rmdir("data"); file_put_contents("new.txt", "x"); rename("main.php", "gone.php"); chmod(".", 0);'];
        yield 'mail and logs' => ['@mail("a@example.com", "s", "t");'];
        yield 'the classes of files' => ['foreach (["OUT/new.txt", "UP/new.txt"] as $path) { try { (new SplFileObject($path, "w"))->fwrite("x"); } catch (Exception $e) {} }'];
    }

    #[DataProvider('provideWrites')]
    public function testChangesNothingOfTheMachine(string $code): void
    {
        $this->run_($code);
        $this->assertNothingChanged();
    }

    private function assertNothingChanged(): void
    {
        clearstatcache();
        self::assertSame('<?php echo "SECRET";', file_get_contents("{$this->home}/out/secret.txt"));
        self::assertGreaterThan(1000, filemtime("{$this->home}/out/secret.txt"));
        self::assertSame(['.', '..', 'deep', 'secret.txt'], scandir("{$this->home}/out"));
        self::assertSame(['.', '..', '.env', 'away', 'data', 'main.php', 'settings.txt'], scandir("{$this->home}/program"));
        self::assertSame('known', file_get_contents("{$this->home}/program/data/known.txt"));
        self::assertSame(['.', '..'], scandir("{$this->home}/runs"), 'The directory of the run is still there');
    }

    /** @return iterable<string, array{string, string}> what is refused, with a part of why */
    public static function provideRefusals(): iterable
    {
        yield 'http' => ['file_get_contents("http://localhost/");', 'http:// is not modelled'];
        yield 'ftp' => ['file_get_contents("ftp://localhost/");', 'ftp:// is not modelled'];
        yield 'phar' => ['file_get_contents("phar://data/x.phar/y");', 'phar:// is not modelled'];
        yield 'an open file of the process' => ['fopen("php://fd/3", "r");', 'the first three open files'];
        yield 'a connection' => ['fsockopen("192.0.2.1", 80);', 'nothing here reaches the network'];
        yield 'a name' => ['gethostbyname("example.com");', 'nothing here reaches the network'];
        yield 'a filter of another program' => ['stream_filter_append(fopen("php://memory", "w+"), "tlaphp.1.x");', 'tlaphp.'];
        yield 'a filter of another program in a path' => ['file_get_contents("php://filter/tlaphp.1.x/resource=data/known.txt");', 'tlaphp.'];
        yield 'system()' => ['system("touch OUT/new.txt");', 'runs a program outside of PHP'];
        yield 'passthru()' => ['passthru("touch OUT/new.txt");', 'runs a program outside of PHP'];
        yield 'exec()' => ['exec("touch OUT/new.txt");', 'runs a program outside of PHP'];
        yield 'shell_exec()' => ['shell_exec("touch OUT/new.txt");', 'runs a program outside of PHP'];
        yield 'popen()' => ['popen("touch OUT/new.txt", "r");', 'runs a program outside of PHP'];
        yield 'proc_open()' => ['proc_open("touch OUT/new.txt", [], $pipes);', 'runs a program outside of PHP'];
        yield 'proc_open() with words' => ['proc_open(["touch", "OUT/new.txt"], [["pipe", "r"], ["file", "new.txt", "w"]], $pipes);', 'runs a program outside of PHP'];
        yield 'a name that comes from the program' => ['$name = "sys" . "tem"; $name("touch OUT/new.txt");', 'runs a program outside of PHP'];
        yield 'a program' => ['mail("a@example.com", "s", "t");', 'no program is started'];
    }

    #[DataProvider('provideRefusals')]
    public function testRefuses(string $code, string $why): void
    {
        self::assertMatchesRegularExpression('~REFUSED: .*' . preg_quote($why, '~') . '~', $this->run_($code));
        $this->assertNothingChanged();
    }

    public function testNothingAnswersWhereNoServerOfTheProgramIs(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        $name = stream_socket_get_name($server, false);
        self::assertStringContainsString('bool(false)', $this->run_("var_dump(@stream_socket_client('tcp://{$name}'));"));
        $read = [$server];
        $none = null;
        self::assertSame(0, stream_select($read, $none, $none, 0), 'It connected to a server of the machine');
    }

    public function testIncludesOnlyWhatTheInterpreterRuns(): void
    {
        $printed = $this->run_('file_put_contents("w.php", "<?php return [__FILE__, function_exists(\"shell_exec\") ? getmypid() : 0, __LINE__];"); $x = include "w.php"; echo $x[0] === __DIR__ . "/w.php" ? "ours" : $x[0]; @include "data:text/plain,<?php echo \"DATA\";";');
        self::assertStringContainsString('ours', $printed);
        self::assertStringNotContainsString('DATA', $printed);
    }

    public function testSeesWhatItComesWithAndKeepsWhatItWrites(): void
    {
        self::assertSame('known|away data main.php new|xyz|1', $this->run_('echo file_get_contents("data/known.txt"), "|"; mkdir("new"); symlink("OUT", "away"); echo implode(" ", array_diff(scandir("."), [".", ".."])), "|"; file_put_contents("new/a", "xyz"); echo file_get_contents(__DIR__ . "/new/../new/a"), "|", count(glob("new/*"));'));
    }
}
