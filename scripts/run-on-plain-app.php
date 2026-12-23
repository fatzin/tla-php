<?php

declare(strict_types=1);

/*
 * Does what tests/fixtures/apps/plain-shop/cases.php says to that application with the web server of PHP and MySQL, and
 * compares the answers and the rows with those in answers.json, or writes them there. PlainAppTest compares `tla php`
 * with that file. With --app it is the shop in one of the frameworks that make-framework-apps.php installed, for
 * FrameworkAppsTest.
 *
 *   php scripts/run-on-plain-app.php [--app slim] [--record] [name ...]
 *
 * The application connects to mysql://app:app@db/app, and every table of that database is DROPPED.
 */

namespace TlaPhp\Scripts;

$words = array_slice($argv, 1);
$apps = dirname(__DIR__) . '/tests/fixtures/apps';
[$app, $root, $cases, $file] = ['', "{$apps}/plain-shop", "{$apps}/plain-shop", "{$apps}/plain-shop/answers.json"];
if (($words[0] ?? '') === '--app') {
    [, $app] = array_splice($words, 0, 2);
    [$root, $cases, $file] = ["{$apps}/built/{$app}", "{$apps}/frameworks", "{$apps}/frameworks/{$app}/answers.json"];
}
// It writes caches and logs, with the paths of the machine that runs it.
exec('cp -r ' . escapeshellarg($root) . ' ' . escapeshellarg($copy = sys_get_temp_dir() . '/tla-php-app'));
$root = $copy;
$public = $root . '/' . (is_dir("{$root}/web") ? 'web' : (is_dir("{$root}/webroot") ? 'webroot' : 'public'));
require __DIR__ . '/lib/PlainAnswers.php';

final class Answer
{
    /** @param array<string, string> $headers */
    public function __construct(public readonly int $status, public readonly string $body, public readonly array $headers = [])
    {
    }
}

final class App
{
    /** @var array<string, string> */
    private array $cookies = [];

    /**
     * @param array<string, string> $headers
     */
    public function request(string $method, string $uri, ?string $body = null, array $headers = []): Answer
    {
        $headers += ['Host' => 'localhost'];
        $headers += $this->cookies === [] ? [] : ['Cookie' => implode('; ', array_map(static fn (string $name, string $value) => "{$name}={$value}", array_keys($this->cookies), $this->cookies))];
        $text = @file_get_contents('http://127.0.0.1:8098' . $uri, false, stream_context_create(['http' => [
            'method' => $method, 'ignore_errors' => true, 'follow_location' => 0, 'content' => $body ?? '',
            'header' => array_map(static fn (string $name, string $value) => "{$name}: {$value}", array_keys($headers), $headers),
        ]]));
        $status = 0;
        $given = [];
        foreach ($http_response_header as $line) {
            if (preg_match('~^HTTP/\S+ (\d+)~', $line, $match) === 1) {
                $status = (int) $match[1];
                continue;
            }
            [$name, $value] = array_map(trim(...), explode(':', $line, 2) + [1 => '']);
            $name = strtolower($name);
            if ($name === 'set-cookie' && preg_match('/^([^=]+)=([^;]*)/', $value, $match) === 1) {
                if ($match[2] === 'deleted' || preg_match('/max-age=0\b|expires=[^;]* 1970 /i', $value) === 1) {
                    unset($this->cookies[$match[1]]);
                } else {
                    $this->cookies[$match[1]] = $match[2];
                }
            }
            $given[$name] = isset($given[$name]) ? "{$given[$name]}, {$value}" : $value;
        }
        return new Answer($status, (string) $text, $given);
    }

    public function get(string $uri): Answer
    {
        return $this->request('GET', $uri);
    }

    /**
     * @param array<string, mixed> $fields
     */
    public function submit(string $uri, array $fields): Answer
    {
        return $this->request('POST', $uri, http_build_query($fields), ['Content-Type' => 'application/x-www-form-urlencoded']);
    }

    /**
     * @param list<int|string> $arguments
     */
    public function command(string $file, array $arguments = []): Answer
    {
        exec('cd ' . escapeshellarg($GLOBALS['root']) . ' && ' . PHP_BINARY . ' ' . implode(' ', array_map(static fn (int|string $word) => escapeshellarg((string) $word), [$file, ...$arguments])), $lines, $code);
        return new Answer($code, implode("\n", $lines) . ($lines === [] ? '' : "\n"));
    }
}

function say(Answer $answer): void
{
    $GLOBALS['said'][] = PlainAnswers::normalize([$answer->status, $answer->body, $answer->headers]);
}

/** @return array<string, list<array<string, ?string>>> */
function readRows(\PDO $database, string $app): array
{
    $rows = [];
    foreach ($app === '' ? PlainAnswers::PLAIN_TABLES : PlainAnswers::TABLES as $table) {
        $rows[$table] = array_map(static fn (array $row) => array_map(static fn (mixed $value) => $value === null ? null : PlainAnswers::clean((string) $value), $row), $database->query("SELECT * FROM `{$table}` ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC));
    }
    return $rows;
}

$database = null;
for ($tries = 0; $database === null; $tries++) {
    try {
        $database = new \PDO('mysql:host=db;dbname=app', 'app', 'app');
    } catch (\PDOException $error) {
        $tries < 60 ? sleep(1) : throw $error;
    }
}
$server = proc_open([PHP_BINARY, '-d', 'output_buffering=4096', '-d', 'display_errors=0', '-S', '127.0.0.1:8098', '-t', $public, ...($app === '' ? [] : ["{$public}/index.php"])], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
usleep(400_000);

$names = array_values(array_diff($words, ['--record']));
$answers = [];
foreach (PlainAnswers::readCases($cases, $app) as $name => $case) {
    if ($names !== [] && !in_array($name, $names, true)) {
        continue;
    }
    $database->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($database->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $table) {
        $database->exec("DROP TABLE `{$table}`");
    }
    $database->exec('SET FOREIGN_KEY_CHECKS = 1');
    foreach (array_filter(array_map(trim(...), explode(';', (string) file_get_contents("{$cases}/schema.sql")))) as $statement) {
        $database->exec($statement);
    }
    foreach (require "{$cases}/rows.php" as [$table, $row]) {
        $database->prepare("INSERT INTO `{$table}` (" . implode(', ', array_map(static fn (string $name) => "`{$name}`", array_keys($row))) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
    }
    $start = readRows($database, $app);
    $said = [];
    (static function (App $app) use ($case): void {
        eval("namespace TlaPhp\\Scripts;\n{$case}");
    })(new App());
    $answers['start'] = $start;
    $answers[$name] = ['answers' => $said] + array_filter(readRows($database, $app), static fn (array $rows, string $table) => $rows !== $start[$table], ARRAY_FILTER_USE_BOTH);
}
proc_terminate($server);

$known = is_file($file) ? json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR) : [];
if (in_array('--record', $words, true)) {
    file_put_contents($file, PlainAnswers::write(array_replace($known, $answers)));
    echo count($answers) - 1, " cases were recorded\n";
    exit(0);
}
$changed = 0;
unset($answers['start']);
foreach ($answers as $name => $answer) {
    if ($answer != ($known[$name] ?? null)) {
        $changed++;
        echo "{$name}:\n  recorded ", json_encode($known[$name] ?? null, JSON_UNESCAPED_SLASHES), "\n  now      ", json_encode($answer, JSON_UNESCAPED_SLASHES), "\n";
    }
}
echo count($answers) - $changed, ' of ', count($answers), " cases have the answers of answers.json\n";
exit($changed === 0 ? 0 : 1);
