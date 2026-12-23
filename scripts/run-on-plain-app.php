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
[$root, $cases, $file] = ["{$apps}/plain-shop", "{$apps}/plain-shop", "{$apps}/plain-shop/answers.json"];
if (($words[0] ?? '') === '--app') {
    [, $name] = array_splice($words, 0, 2);
    [$root, $cases, $file] = ["{$apps}/built/{$name}", "{$apps}/frameworks", "{$apps}/frameworks/{$name}/answers.json"];
}
if ($cases !== $root) {
    // It writes caches and logs, with the paths of the machine that runs it.
    exec('cp -r ' . escapeshellarg($root) . ' ' . escapeshellarg($copy = sys_get_temp_dir() . '/tla-php-app'));
    $root = $copy;
}
$public = $root . '/' . (is_dir("{$root}/web") ? 'web' : (is_dir("{$root}/webroot") ? 'webroot' : 'public'));
require __DIR__ . '/lib/PlainAnswers.php';

final class App
{
    /** @var array<string, string> */
    private array $cookies = [];

    /**
     * @param array<string, string> $headers
     * @return array{int, string, array<string, string>}
     */
    public function request(string $method, string $uri, ?string $body = null, array $headers = []): array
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
                if ($match[2] === 'deleted') {
                    unset($this->cookies[$match[1]]);
                } else {
                    $this->cookies[$match[1]] = $match[2];
                }
            }
            $given[$name] = isset($given[$name]) ? "{$given[$name]}, {$value}" : $value;
        }
        return [$status, (string) $text, $given];
    }

    /** @return array{int, string, array<string, string>} */
    public function get(string $uri): array
    {
        return $this->request('GET', $uri);
    }

    /**
     * @param array<string, mixed> $fields
     * @return array{int, string, array<string, string>}
     */
    public function submit(string $uri, array $fields): array
    {
        return $this->request('POST', $uri, http_build_query($fields), ['Content-Type' => 'application/x-www-form-urlencoded']);
    }

    /**
     * @param list<int|string> $arguments
     * @return array{int, string, array<string, string>}
     */
    public function command(string $file, array $arguments = []): array
    {
        exec('cd ' . escapeshellarg($GLOBALS['root']) . ' && ' . PHP_BINARY . ' ' . implode(' ', array_map(static fn (int|string $word) => escapeshellarg((string) $word), [$file, ...$arguments])), $lines, $code);
        return [$code, implode("\n", $lines) . ($lines === [] ? '' : "\n"), []];
    }
}

/** @param array{int, string, array<string, string>} $answer */
function say(array $answer): void
{
    $GLOBALS['said'][] = PlainAnswers::normalize($answer);
}

$database = null;
for ($tries = 0; $database === null; $tries++) {
    try {
        $database = new \PDO('mysql:host=db;dbname=app', 'app', 'app');
    } catch (\PDOException $error) {
        $tries < 60 ? sleep(1) : throw $error;
    }
}
$server = proc_open([PHP_BINARY, '-d', 'output_buffering=4096', '-d', 'display_errors=0', '-S', '127.0.0.1:8098', '-t', $public, ...($cases === $root ? [] : ["{$public}/index.php"])], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
usleep(400_000);

$names = array_values(array_diff($words, ['--record']));
$answers = [];
foreach (require "{$cases}/cases.php" as $name => $case) {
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
    $said = [];
    $app = new App();
    eval("namespace TlaPhp\\Scripts;\n{$case}");
    $rows = [];
    foreach ($cases === $root ? ['users', 'products', 'coupons', 'redemptions'] : ['products', 'sales'] as $table) {
        $rows[$table] = array_map(static fn (array $row) => array_map(static fn (mixed $value) => $value === null ? null : PlainAnswers::clean((string) $value), $row), $database->query("SELECT * FROM `{$table}` ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC));
    }
    $answers[$name] = ['answers' => $said, 'rows' => $rows];
}
proc_terminate($server);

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
