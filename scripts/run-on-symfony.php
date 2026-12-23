<?php

declare(strict_types=1);

/*
 * Does what tests/fixtures/apps/symfony-shop/cases.php says to that application with PHP and MySQL, and compares the
 * answers and the rows with those in answers.json, or writes them there. SymfonyAppTest compares `tla php` with that file.
 *
 *   composer install --working-dir=tests/fixtures/apps/symfony-shop --no-scripts
 *   php tests/fixtures/apps/symfony-shop/warm.php
 *   php scripts/run-on-symfony.php [--record] [name ...]
 *
 * The application connects to mysql://app:app@db/app, and every table of that database is DROPPED.
 */

namespace TlaPhp\Scripts;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Request;

$root = dirname(__DIR__) . '/tests/fixtures/apps/symfony-shop';
require "{$root}/vendor/autoload.php";
require __DIR__ . '/lib/SymfonyAnswers.php';

final class Said
{
    /** @param array<string, string> $headers */
    public function __construct(public readonly int $status, public readonly string $body, public readonly array $headers = [])
    {
    }
}

/** What TlaPhp\Php\App does in a scenario. */
final class App
{
    /** @var array<string, string> */
    private array $cookies = [];

    /** @param array<string, string> $headers */
    public function request(string $method, string $uri, mixed $body = null, array $headers = []): Said
    {
        $headers += ['Accept' => 'application/json'];
        if (is_array($body)) {
            $body = json_encode($body, JSON_THROW_ON_ERROR);
            $headers += ['Content-Type' => 'application/json'];
        }
        $server = [];
        foreach ($headers as $name => $value) {
            $name = strtoupper(strtr($name, '-', '_'));
            $server[$name === 'CONTENT_TYPE' ? $name : "HTTP_{$name}"] = $value;
        }
        $fields = [];
        if (($headers['Content-Type'] ?? '') === 'application/x-www-form-urlencoded') {
            parse_str($body, $fields);
        }
        // The same process answers them all, and PHP keeps the session of the last one.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $_SESSION = [];
        session_id('');
        $kernel = new \App\Kernel('prod', false);
        $request = Request::create($uri, $method, $fields, $this->cookies, [], $server, $body);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->isCleared()) {
                unset($this->cookies[$cookie->getName()]);
            } else {
                $this->cookies[$cookie->getName()] = (string) $cookie->getValue();
            }
        }
        return new Said($response->getStatusCode(), (string) $response->getContent(), array_map(static fn (array $values) => implode(', ', $values), $response->headers->all()));
    }

    public function get(string $uri): Said
    {
        return $this->request('GET', $uri);
    }

    public function post(string $uri, mixed $body = null): Said
    {
        return $this->request('POST', $uri, $body);
    }

    /** @param array<string, mixed> $fields */
    public function submit(string $uri, array $fields): Said
    {
        return $this->request('POST', $uri, http_build_query($fields), ['Content-Type' => 'application/x-www-form-urlencoded']);
    }

    /** @param array<int|string, mixed> $arguments */
    public function command(string $name, array $arguments = []): Said
    {
        $console = new Application(new \App\Kernel('prod', false));
        $console->setAutoExit(false);
        $words = ['bin/console', $name];
        foreach ($arguments as $key => $value) {
            $words[] = is_int($key) || $key[0] !== '-' ? (string) $value : ($value === true ? $key : "{$key}={$value}");
        }
        $output = new BufferedOutput();
        return new Said($console->run(new ArgvInput($words), $output), $output->fetch());
    }
}

function token(Said $page): string
{
    preg_match('/name="(?:_csrf_token|form\[_token\])"[^>]*value="([^"]+)"/', $page->body, $match);
    return $match[1] ?? '';
}

function say(Said $answer): Said
{
    $GLOBALS['said'][] = SymfonyAnswers::normalize([$answer->status, $answer->body, $answer->headers]);
    return $answer;
}

function remove(string $path): void
{
    foreach (is_dir($path) ? array_diff((array) scandir($path), ['.', '..']) : [] as $name) {
        remove("{$path}/{$name}");
    }
    is_dir($path) ? rmdir($path) : (is_file($path) ? unlink($path) : null);
}

// Nothing is printed before the end: a session cannot start after that.
putenv('SHELL_VERBOSITY=0');
$database = null;
for ($tries = 0; $database === null; $tries++) {
    try {
        $database = new \PDO('mysql:host=db;dbname=app', 'app', 'app');
    } catch (\PDOException $error) {
        $tries < 60 ? sleep(1) : throw $error;
    }
}
// The other server that this application asks for something.
$script = tempnam(sys_get_temp_dir(), 'tla');
file_put_contents($script, <<<'PHP'
    <?php
    $of = $_GET['of'] ?? '';
    header('Content-Type: ' . ($of === 'text' ? 'text/plain' : 'application/json'));
    http_response_code(['down' => 500, 'nothing' => 404][$of] ?? 200);
    echo ['down' => '{}', 'nothing' => '{}', 'text' => 'hello'][$of] ?? json_encode(['rate' => '1.5' . $_SERVER['HTTP_X_KEY']]);
    PHP);
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:8099', $script], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
usleep(400_000);

$words = array_slice($argv, 1);
$names = array_values(array_diff($words, ['--record']));
$answers = [];
foreach (require "{$root}/cases.php" as $name => $case) {
    if ($names !== [] && !in_array($name, $names, true)) {
        continue;
    }
    foreach (["{$root}/var/cache/prod/pools/app", "{$root}/var/share", "{$root}/var/data-1.txt"] as $path) {
        remove($path);
    }
    $kernel = new \App\Kernel('prod', false);
    $kernel->boot();
    $manager = $kernel->getContainer()->get('doctrine')->getManager();
    foreach ($database->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $table) {
        $database->exec("DROP TABLE `{$table}`");
    }
    (new \Doctrine\ORM\Tools\SchemaTool($manager))->createSchema($manager->getMetadataFactory()->getAllMetadata());
    foreach (require "{$root}/rows.php" as [$table, $row]) {
        $database->prepare("INSERT INTO `{$table}` (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
    }
    $said = [];
    $app = new App();
    eval("namespace TlaPhp\\Scripts;\n{$case}");
    // The work of the queue, as long as there is any.
    $app->command('messenger:consume', ['async', '--limit' => 2, '--time-limit' => 1]);
    $rows = [];
    foreach (['users', 'Slot', 'Booking', 'Purchase'] as $table) {
        $rows[$table] = array_map(static fn (array $row) => array_map(strval(...), $row), $database->query("SELECT * FROM `{$table}` ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC));
    }
    $answers[$name] = ['answers' => $said, 'rows' => $rows];
}
proc_terminate($server);
unlink($script);

$file = "{$root}/answers.json";
$known = is_file($file) ? json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR) : [];
if (in_array('--record', $words, true)) {
    file_put_contents($file, json_encode($answers + $known, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
    echo count($answers), " cases were recorded\n";
    exit(0);
}
$changed = 0;
foreach ($answers as $name => $answer) {
    if ($answer != ($known[$name] ?? null)) {
        $changed++;
        echo "{$name}:\n  recorded ", json_encode($known[$name] ?? null, JSON_UNESCAPED_SLASHES), "\n  now      ", json_encode($answer, JSON_UNESCAPED_SLASHES), "\n";
    }
}
echo count($answers) - $changed, ' of ', count($answers), " cases have the answers of answers.json\n";
exit($changed === 0 ? 0 : 1);
