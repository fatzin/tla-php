<?php

declare(strict_types=1);

/*
 * Does what tests/fixtures/apps/laravel-shop/cases.php says to that application with PHP and MySQL, and compares the
 * answers and the rows with those in answers.json, or writes them there. LaravelAppTest compares `tla php` with that file.
 *
 *   composer install --working-dir=tests/fixtures/apps/laravel-shop --no-scripts
 *   php scripts/run-on-laravel-app.php [--record] [name ...]
 *
 * The application connects to mysql://app:app@db/app, and every table of that database is DROPPED.
 */

namespace TlaPhp\Scripts;

use Illuminate\Contracts\Console\Kernel as Console;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Request;
use Symfony\Component\Console\Output\BufferedOutput;

$root = dirname(__DIR__) . '/tests/fixtures/apps/laravel-shop';
require "{$root}/vendor/autoload.php";
require __DIR__ . '/lib/LaravelAnswers.php';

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

    private static ?object $last = null;
    private ?string $user = null;
    private ?string $token = null;

    /** The application as public/index.php makes it, or as artisan does. */
    public static function start(string $kernel): object
    {
        // Each request has its own connection, and the one before is over.
        self::$last !== null && self::$last->bound('db') && array_map(static fn (string $name) => self::$last['db']->purge($name), array_keys(self::$last['db']->getConnections()));
        self::$last = $app = require $GLOBALS['root'] . '/bootstrap/app.php';
        \Closure::bind(function () use ($kernel): void { $this->isRunningInConsole = $kernel === Console::class; }, $app, \Illuminate\Foundation\Application::class)();
        $app->instance('request', Request::create('http://localhost'));
        $app->make($kernel)->bootstrap();
        $app['events']->listen(\Illuminate\Mail\Events\MessageSent::class, static function (object $event): void {
            $GLOBALS['mail'][] = implode(', ', array_map(static fn (object $address) => $address->getAddress(), $event->message->getTo()));
        });
        return $app;
    }

    public function as(string $email): self
    {
        $app = new self();
        $app->user = $email;
        return $app;
    }

    /** @param array<string, string> $headers */
    public function request(string $method, string $uri, mixed $body = null, array $headers = []): Said
    {
        $app = self::start(Kernel::class);
        $headers += ['Accept' => 'application/json'];
        if (is_array($body)) {
            $body = json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            $headers += ['Content-Type' => 'application/json'];
        }
        $fields = [];
        if (($headers['Content-Type'] ?? '') === 'application/x-www-form-urlencoded') {
            parse_str($body, $fields);
        }
        if (!str_starts_with($uri, '/api/')) {
            $this->open($app, !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true) && !isset($fields['_token']));
            $headers += $this->token === null || isset($fields['_token']) ? [] : ['X-CSRF-TOKEN' => $this->token];
        } elseif ($this->user !== null) {
            $app['auth']->guard()->setUser(\App\Models\User::where('email', $this->user)->firstOrFail());
        }
        $server = [];
        foreach ($headers as $name => $value) {
            $name = strtoupper(strtr($name, '-', '_'));
            $server[$name === 'CONTENT_TYPE' ? $name : "HTTP_{$name}"] = $value;
        }
        $request = Request::createFromBase(\Symfony\Component\HttpFoundation\Request::create($uri, $method, $fields, $this->cookies, [], $server, $body));
        $kernel = $app->make(Kernel::class);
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

    /** A session as the login page would leave it. */
    private function open(object $app, bool $needsToken): void
    {
        $name = $app['config']->get('session.cookie');
        if (isset($this->cookies[$name]) || ($this->user === null && !$needsToken)) {
            return;
        }
        $session = $app->make('session')->driver();
        $session->start();
        if ($this->user !== null) {
            $user = \App\Models\User::where('email', $this->user)->firstOrFail();
            $session->put($app['auth']->guard()->getName(), $user->id);
            $session->put('password_hash_web', $app['auth']->guard()->hashPasswordForCookie($user->password));
        }
        $this->token = $session->token();
        $session->save();
        $encrypter = $app->make('encrypter');
        $this->cookies[$name] = $encrypter->encrypt(CookieValuePrefix::create($name, $encrypter->getKey()) . $session->getId(), false);
        $app->make('session')->forgetDrivers();
        $app['auth']->forgetGuards();
        $app->forgetInstance('session.store');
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

    /** @param array<string, mixed> $arguments */
    public function command(string $name, array $arguments = []): Said
    {
        $app = self::start(Console::class);
        $output = new BufferedOutput();
        $status = $app->make(Console::class)->call($name, $arguments, $output);
        return new Said($status, $output->fetch());
    }
}

function token(Said $page): string
{
    preg_match('/name="_token" value="([^"]+)"/', $page->body, $match);
    return $match[1] ?? '';
}

function say(Said $answer): Said
{
    $GLOBALS['said'][] = LaravelAnswers::normalize([$answer->status, $answer->body, $answer->headers]);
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
    foreach (['storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/app/private/notes'] as $path) {
        foreach (is_dir("{$root}/{$path}") ? array_diff((array) scandir("{$root}/{$path}"), ['.', '..', '.gitignore']) : [] as $entry) {
            remove("{$root}/{$path}/{$entry}");
        }
    }
    $database->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($database->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $table) {
        $database->exec("DROP TABLE `{$table}`");
    }
    $database->exec('SET FOREIGN_KEY_CHECKS = 1');
    App::start(Console::class)->make(Console::class)->call('migrate', ['--force' => true]);
    foreach (require "{$root}/rows.php" as [$table, $row]) {
        $database->prepare("INSERT INTO `{$table}` (" . implode(', ', array_map(static fn (string $name) => "`{$name}`", array_keys($row))) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
    }
    $mail = [];
    $said = [];
    $app = new App();
    eval("namespace TlaPhp\\Scripts;\n{$case}");
    // The work of the queue, as long as there is any.
    $app->command('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);
    $rows = [];
    foreach (['users', 'products', 'orders', 'lines', 'notifications', 'personal_access_tokens'] as $table) {
        $rows[$table] = array_map(static fn (array $row) => array_map(static fn (mixed $value) => $value === null ? null : (string) $value, $row), $database->query("SELECT * FROM `{$table}` ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC));
    }
    $answers[$name] = ['answers' => $said, 'rows' => LaravelAnswers::normalizeRows($rows), 'mail' => $mail];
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
