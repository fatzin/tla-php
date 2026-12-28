<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Scripts\PlainAnswers;

require_once __DIR__ . '/AsksPages.php';

/**
 * An application without a framework, with pages, sessions, mysqli and global variables, answers scenarios as it
 * answered the web server of PHP with MySQL: see scripts/run-on-plain-app.php.
 */
final class PlainAppTest extends TestCase
{
    use AsksPages;

    private const string APP = __DIR__ . '/../fixtures/apps/plain-shop';
    /** @return iterable<string, array{string}> */
    public static function provideCases(): iterable
    {
        foreach (array_keys(require self::APP . '/cases.php') as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('provideCases')]
    public function testAnswersAsPhpDoes(string $name): void
    {
        $this->checkAnswers(self::APP, self::APP, self::APP . '/answers.json', $name, PlainAnswers::PLAIN_TABLES);
    }

    /** Two requests with one coupon: both read it before either writes. */
    public function testFindsTheRaceOfTwoRequests(): void
    {
        $scenario = <<<'PHP'
            #[Scenario] final class OneCoupon
            {
                public function setUp(): void
                {
                    Model::schema('schema.sql');
                    foreach (require \TlaPhp\root() . '/rows.php' as [$table, $row]) {
                        Model::insert($table, $row);
                    }
                }
                #[Process(times: 2)] public function redeem(App $app): void
                {
                    $app->as(['user_id' => USER])->submit('/redeem.php', ['code' => 'WELCOME']);
                }
                #[Invariant] public function isUsedOnce(): bool { return Model::rows('coupons')[0]['used'] <= 1; }
            }
            PHP;
        $text = $this->runScenario(self::APP, str_replace('USER', '1', $scenario));
        self::assertStringContainsString('Invariant violated: OneCoupon::isUsedOnce()', $text);
        self::assertStringContainsString('includes/Coupons.php', $text);
    }

    /** Without the reason, a table that is not there looks like a mistake of the scenario. */
    public function testSaysWhyTheMigrationsDidNotRun(): void
    {
        $said = $this->runScenario((string) realpath(__DIR__ . '/../fixtures/apps/broken-console'), <<<'PHP'
            #[Scenario] final class OneRow
            {
                public function setUp(): void { \TlaPhp\Php\Rows::add('products'); }
                #[Process] public function client(App $app): void { $app->get('/index.php'); }
            }
            PHP);
        self::assertStringContainsString('found no table products', $said);
        self::assertStringContainsString('The migrations did not all run: There is no module gii', $said);
    }

    /** The constants are not those of the parser that TLA-PHP itself is made with, which defines the same ones. */
    public function testRunsWhatTheFileOfAClassIncludes(): void
    {
        $app = sys_get_temp_dir() . '/tla-includes-' . bin2hex(random_bytes(4));
        mkdir("{$app}/src", 0o777, true);
        $files = [
            'composer.json' => '{"autoload": {"psr-4": {"Shop\\\\": "src/"}}}',
            'src/Kinds.php' => "<?php\nnamespace Shop;\nrequire __DIR__ . '/tokens.php';\nfinal class Kinds { public static function all(): array { return [\\defined('T_VOID_CAST'), \\T_VOID_CAST, SHOP_KIND]; } }\n",
            'src/tokens.php' => "<?php\nnamespace Shop;\nif (!\\function_exists('Shop\\define_all')) { function define_all(): void { \\define('SHOP_KIND', 7); \\defined('T_VOID_CAST') || \\define('T_VOID_CAST', -70); } define_all(); }\n",
        ];
        foreach ($files as $name => $text) {
            file_put_contents("{$app}/{$name}", $text);
        }
        try {
            $said = $this->runScenario($app, <<<'PHP'
                #[Scenario] final class Reads
                {
                    public function boot(App $app): void {}
                    #[Process(times: 2)] public function read(): void { Model::record('kinds', \Shop\Kinds::all()); }
                    #[AtEnd] public function areThere(): bool { return Model::recorded('kinds') === array_fill(0, 2, [true, PHP_VERSION_ID < 80500 ? -70 : T_VOID_CAST, 7]); }
                }
                PHP);
        } finally {
            array_map(static fn (string $name) => unlink("{$app}/{$name}"), array_keys($files));
            rmdir("{$app}/src");
            rmdir($app);
        }
        self::assertStringStartsWith('No error found', $said);
    }

    /** Who is refused may have been the first to write something small, which the other one does when it comes first. */
    public function testARefusalAfterASmallWriteIsStillARefusal(): void
    {
        $app = sys_get_temp_dir() . '/tla-refusal-' . bin2hex(random_bytes(4));
        mkdir($app);
        $page = static fn (string $ignore) => "<?php\n\$db = new PDO('mysql:host=db', '', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);\n\$db->exec('UPDATE tokens SET used = 1 WHERE id = 1');\n"
            . "if (\$db->query('SELECT COUNT(*) FROM links')->fetchColumn() > 0 || \$db->exec(\"INSERT{$ignore} INTO links (url) VALUES ('a')\") === 0) { http_response_code(422); echo 'taken'; }\n";
        $scenario = static fn (string $unique) => "#[Scenario] final class Adds
            {
                public function setUp(): void
                {
                    Model::table('tokens', ['id' => 'integer', 'used' => 'integer']);
                    Model::table('links', ['id' => 'integer', 'url' => 'string']{$unique});
                    Model::insert('tokens', ['id' => 1, 'used' => 0]);
                }
                #[Process(times: 2)] public function add(App \$app): void { \$app->post('/index.php'); }
            }";
        try {
            file_put_contents("{$app}/index.php", $page(' IGNORE'));
            $right = $this->runScenario($app, $scenario(", unique: [['url']]"));
            file_put_contents("{$app}/index.php", $page(''));
            $wrong = $this->runScenario($app, $scenario(''));
        } finally {
            unlink("{$app}/index.php");
            rmdir($app);
        }
        self::assertStringStartsWith('No error found', $right);
        self::assertStringContainsString("They got in each other's way", $wrong);
    }

    /** Without a framework nothing makes the services of a request, so nothing could give another one. */
    public function testRefusesToBindForAPage(): void
    {
        $said = $this->runScenario(self::APP, <<<'PHP'
            final class Other {}
            #[Scenario, \TlaPhp\Php\Attribute\Bind(\Coupons::class, Other::class)] final class WithAnother
            {
                public function setUp(): void { Model::schema('schema.sql'); }
                #[Process] public function redeem(App $app): void { $app->get('/index.php'); }
            }
            PHP);
        self::assertStringContainsString('#[Bind]', $said);
        self::assertStringNotContainsString('No error found', $said);
    }
}
