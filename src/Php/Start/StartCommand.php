<?php

declare(strict_types=1);

namespace TlaPhp\Php\Start;

use TlaPhp\Cli\CommandName;

/** `tla doctor` and `tla new`: what helps to write the first scenario of a project. */
final class StartCommand
{
    /**
     * @param resource $stdout
     * @param resource $stderr
     */
    public function __construct(private $stdout, private $stderr)
    {
    }

    /** @param list<string> $arguments */
    public function doctor(array $arguments): int
    {
        $isJson = false;
        $limit = 5;
        $path = null;
        foreach ($arguments as $index => $argument) {
            if (in_array($argument, ['--project', '-project'], true) && isset($arguments[$index + 1])) {
                continue; // `tla new` and `tla php` take the directory like that
            }
            if (in_array($argument, ['--json', '-json'], true)) {
                $isJson = true;
            } elseif (in_array($argument, ['--all', '-all'], true)) {
                $limit = PHP_INT_MAX;
            } elseif (str_starts_with($argument, '-') || $path !== null) {
                return $this->fail("tla doctor [DIR] [--all] [--json]: unexpected {$argument}");
            } else {
                $path = $argument;
            }
        }
        $root = self::findProject($path ?? '.');
        if ($root === null) {
            return $this->fail(($path ?? 'This directory') . ' is not a project: there is no composer.json in it, nor above it.');
        }
        self::allowMemory();
        $found = (new Doctor($root))->examine($limit);
        fwrite($this->stdout, $isJson ? json_encode($found, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n" : Doctor::toText($found));
        return $found['status'] === 'ok' ? 0 : 255;
    }

    /** @param list<string> $arguments */
    public function routes(array $arguments): int
    {
        $isJson = $isWhole = false;
        $path = $search = null;
        for ($i = 0; $i < count($arguments); $i++) {
            $option = '--' . ltrim($arguments[$i], '-');
            if ($arguments[$i][0] !== '-' && $search === null) {
                $search = $arguments[$i];
            } elseif ($option === '--project' && isset($arguments[$i + 1])) {
                $path = $arguments[++$i];
            } elseif ($option === '--json') {
                $isJson = true;
            } elseif ($option === '--all') {
                $isWhole = true;
            } else {
                return $this->fail("tla routes [TEXT] [--project DIR] [--all] [--json]: unexpected {$arguments[$i]}");
            }
        }
        // `tla doctor DIR` takes the directory like that.
        if ($search !== null && $path === null && is_dir($search) && !str_starts_with($search, '/api')) {
            [$path, $search] = [$search, null];
        }
        $root = self::findProject($path ?? '.');
        if ($root === null) {
            return $this->fail(($path ?? 'This directory') . ' is not a project: there is no composer.json in it, nor above it.');
        }
        self::allowMemory();
        $reader = new Routes($root);
        ['routes' => $routes, 'notes' => $notes, 'problem' => $problem] = $reader->read();
        if ($routes === [] && $problem !== null) {
            fwrite($this->stderr, "The application did not start, so its routes are not known:\n  {$problem}\n");
            return 255;
        }
        $sources = new Sources($root);
        $routes = $reader->weigh($routes, $sources, new EffectReader($sources));
        $all = count($routes);
        if ($search !== null) {
            $routes = array_values(array_filter($routes, static fn (array $route) => stripos("{$route['method']} {$route['path']} {$route['code']} {$route['name']}", $search) !== false));
        }
        if ($isJson) {
            fwrite($this->stdout, json_encode(['project' => $root, 'routes' => $routes, 'notes' => $notes], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
            return 0;
        }
        $tla = CommandName::get();
        $project = getcwd() === $root ? '' : ' --project ' . escapeshellarg($root);
        $lines = [$all . ' route' . ($all === 1 ? '' : 's') . ($search === null ? '' : ', ' . count($routes) . " with `{$search}`") . '. Those where two requests at the same time may matter come first: a guess from the text of the code, not errors that were found.'];
        $risky = array_filter($routes, static fn (array $route) => $route['weight'] > 0);
        foreach (array_values($isWhole ? $risky : array_slice($risky, 0, 8)) as $index => $route) {
            array_push($lines, '', sprintf('%3d. %s %s', $index + 1, $route['method'], $route['path']), '     ' . self::nameCode($route), ...array_map(static fn (array $reason) => "     - {$reason['text']}", $route['reasons']), ...["     {$tla} new '{$route['method']} {$route['path']}'{$project}"]);
        }
        $rest = array_values(array_filter($routes, static fn (array $route) => $route['weight'] === 0));
        if (!$isWhole && count($risky) > 8) {
            array_push($lines, '', '     ' . (count($risky) - 8) . ' more like these: --all shows them.');
        }
        if ($rest !== []) {
            array_push($lines, '', $risky === [] ? 'Nothing stands out in them:' : 'The others:');
            foreach ($isWhole ? $rest : array_slice($rest, 0, 15) as $route) {
                $lines[] = sprintf('  %-7s %s', $route['method'], $route['path']) . ($route['class'] === null ? ($route['code'] === '' ? '' : "  ({$route['code']})") : '  ' . self::nameCode($route));
            }
            if (!$isWhole && count($rest) > 15) {
                $lines[] = '  and ' . (count($rest) - 15) . ' more: --all shows them.';
            }
        }
        fwrite($this->stdout, implode("\n", $lines) . "\n");
        return 0;
    }

    /** @param array<string, mixed> $route */
    private static function nameCode(array $route): string
    {
        return str_ends_with($route['class'], '.php') ? $route['class'] : "{$route['class']}::{$route['function']}()";
    }

    /** @param list<string> $arguments */
    public function create(array $arguments): int
    {
        $usage = "tla new 'App\\Service\\Checkout::pay' [--project DIR] [--output FILE | --stdout]";
        $options = ['--project' => null, '--output' => null];
        $target = null;
        $isPrinted = false;
        for ($i = 0; $i < count($arguments); $i++) {
            $option = '--' . ltrim($arguments[$i], '-');
            if (!str_starts_with($arguments[$i], '-')) {
                if ($target !== null) {
                    return $this->fail("{$usage}: unexpected {$arguments[$i]}");
                }
                $target = $arguments[$i];
            } elseif ($option === '--stdout') {
                $isPrinted = true;
            } elseif (array_key_exists($option, $options) && isset($arguments[$i + 1])) {
                $options[$option] = $arguments[++$i];
            } else {
                return $this->fail("{$usage}: unexpected {$arguments[$i]}");
            }
        }
        if ($target === null) {
            return $this->fail("{$usage}\n\n`" . CommandName::get() . " doctor` says which methods are worth one.");
        }
        $root = self::findProject($options['--project'] ?? '.');
        if ($root === null) {
            return $this->fail('There is no composer.json here, nor above: say where the application is with --project DIR.');
        }
        self::allowMemory();
        if (preg_match('~^(?:(GET|POST|PUT|PATCH|DELETE|ANY)\s+)?(/\S*)$~i', $target, $match) === 1) {
            return $this->createForRoute($root, strtoupper($match[1]), $match[2], $options['--output'], $isPrinted);
        }
        $sources = new Sources($root);
        [$name, $method] = [...explode('::', rtrim($target, '()'), 2), null];
        $classes = $sources->search(str_replace('/', '\\', (string) $name));
        if ($classes === []) {
            $near = array_filter($sources->classes, static fn (array $class) => stripos($class['name'], (string) preg_replace('/^.*\\\\/', '', (string) $name)) !== false);
            return $this->fail("There is no class {$name} in " . implode(', ', $sources->directories) . " of {$root}." . ($near === [] ? '' : ' Near it: ' . implode(', ', array_slice(array_column($near, 'name'), 0, 5)) . '.'));
        }
        if (count($classes) > 1) {
            return $this->fail("{$name} may be any of these, so give the full name: " . implode(', ', $classes) . '.');
        }
        [$class] = $classes;
        $methods = [];
        foreach ($sources->find($class)['node']->getMethods() as $one) {
            if ($one->isPublic() && (!$one->isMagic() || $one->name->toLowerString() === '__invoke')) {
                $methods[] = $one->name->toString();
            }
        }
        // A command of Symfony has only execute(), which is protected.
        $method ??= count($methods) === 1 ? $methods[0] : (array_values(array_intersect(['__invoke', 'handle', 'process'], $methods))[0] ?? ($sources->findMethod($class, 'execute') === null ? null : 'execute'));
        if ($method === null || $sources->findMethod($class, $method) === null) {
            return $this->fail(($method === null ? "Which method of {$class}?" : "{$class} has no method {$method}().") . ' It has ' . ($methods === [] ? 'none that are public.' : implode(', ', $methods) . '.'));
        }
        [$name, $text] = (new Skeleton($sources, new EffectReader($sources)))->write($class, $method);
        if ($isPrinted) {
            fwrite($this->stdout, $text);
            return 0;
        }
        $file = $options['--output'] ?? "{$root}/scenarios/{$name}.php";
        $failure = $this->save($file, $text);
        if ($failure !== null) {
            return $failure;
        }
        [$shown, $project] = self::showFile($file, $root);
        $tla = CommandName::get();
        fwrite($this->stdout, "Wrote {$shown}.\n\n  1. Run it: {$tla} php {$shown}{$project}\n     It fails, since holds() is false, and shows what the processes did.\n  2. In setUp(), give the rows the values that matter.\n  3. In holds(), say what must be true in the end, and run it again.\n");
        return 0;
    }

    /** @return int|null the exit code, when it was not written */
    private function save(string $file, string $text): ?int
    {
        if (file_exists($file)) {
            return $this->fail("{$file} exists already, and is left as it is. --output FILE writes to another one.");
        }
        if (!is_dir(dirname($file)) && !@mkdir(dirname($file), 0777, true)) {
            return $this->fail('Cannot make the directory ' . dirname($file) . '.');
        }
        return @file_put_contents($file, $text) === false ? $this->fail("Cannot write {$file}.") : null;
    }

    /** @return array{string, string} the file as it is called from here, and the option that says whose it is */
    private static function showFile(string $file, string $root): array
    {
        $here = getcwd() . '/';
        $isOutside = !str_starts_with((string) realpath($file), "{$root}/") || !is_file("{$root}/composer.json");
        return [str_starts_with($file, $here) ? substr($file, strlen($here)) : $file, $isOutside ? ' --project ' . escapeshellarg($root) : ''];
    }

    /** A scenario for a request, which is sent once to say what it answers. */
    private function createForRoute(string $root, string $method, string $path, ?string $output, bool $isPrinted): int
    {
        $reader = new Routes($root);
        ['routes' => $routes, 'tables' => $tables, 'schema' => $schema, 'problem' => $problem] = $reader->read();
        if ($routes === [] && $problem !== null) {
            fwrite($this->stderr, "The application did not start, so its routes are not known:\n  {$problem}\n");
            return 255;
        }
        $sources = new Sources($root);
        $effects = new EffectReader($sources);
        $found = array_values(array_filter($routes, static fn (array $route) => $route['path'] === $path && ($method === '' || $route['method'] === $method)))
            ?: array_values(array_filter($routes, static fn (array $route) => ($method === '' || in_array($route['method'], [$method, 'ANY'], true)) && preg_match('~^' . implode('[^/]+', array_map(static fn (string $part) => preg_quote($part, '~'), preg_split('/\{[^}]*\}/', $route['path']) ?: [])) . '$~', $path) === 1));
        if ($found === []) {
            $words = array_filter(explode('/', $path), static fn (string $word) => strlen($word) > 2);
            $near = array_filter($routes, static fn (array $route) => array_filter($words, static fn (string $word) => str_contains($route['path'], $word)) !== []);
            return $this->fail(trim("There is no route {$method} {$path}.") . ($near === [] ? '' : ' Near it: ' . implode(', ', array_slice(array_map(static fn (array $route) => "{$route['method']} {$route['path']}", $near), 0, 6)) . '.') . ' `' . CommandName::get() . ' routes` lists them all.');
        }
        if (count(array_unique(array_column($found, 'method'))) > 1) {
            // Of one path, that which changes something is what two at the same time are about.
            $found = array_values(array_filter($found, static fn (array $route) => $route['method'] !== 'GET'));
        }
        if ($found[0]['method'] === 'ANY' && $method !== '') {
            $found[0]['method'] = $method;
        }
        [$route] = $reader->weigh([$found[0]], $sources, $effects);
        // What it answers says what is missing: somebody who is logged in, or what another server answers.
        $needs = ['isLoggedIn' => false, 'hasServers' => false, 'isAdmin' => false, 'isEmpty' => false];
        $signature = $route['class'] === null ? null : (new RequestReader($sources, $effects, $route['class'], $route['function']))->getSignature();
        $write = static fn (array $needs): array => (new Skeleton($sources, $effects))->writeRoute($route, $tables, $schema, ...$needs);
        [$name, $text, $probe] = $write($needs);
        for ($tries = 0; ; $tries++) {
            $answer = self::ask($root, $probe);
            $more = match (true) {
                $tries === 4 => null,
                is_array($answer) && !$needs['isLoggedIn'] && self::wantsLogin($answer) && $signature === null => 'isLoggedIn',
                is_array($answer) && !$needs['isAdmin'] && $answer[0] === 403 => 'isAdmin',
                is_array($answer) && !$needs['isEmpty'] && in_array($answer[0], [409, 422], true) => 'isEmpty',
                is_string($answer) && !$needs['hasServers'] && str_contains($answer, ' to another server. Say what it answers') => 'hasServers',
                default => null,
            };
            $other = $more === null ? null : $write([$more => true] + $needs);
            if ($more === null || $other[1] === $text) {
                break;
            }
            if ($more === 'isEmpty') {
                $empty = self::ask($root, $other[2]);
                if (!is_array($empty) || $empty[0] >= 400) {
                    break;
                }
            }
            $needs[$more] = true;
            [$name, $text, $probe] = $other;
        }
        ['isLoggedIn' => $isLoggedIn, 'hasServers' => $hasServers] = $needs;
        if ($isPrinted) {
            fwrite($this->stdout, $text);
            return 0;
        }
        $file = $output ?? "{$root}/scenarios/{$name}.php";
        $failure = $this->save($file, $text);
        if ($failure !== null) {
            return $failure;
        }
        [$shown, $project] = self::showFile($file, $root);
        $tla = CommandName::get();
        $lines = ["Wrote {$shown}.", ''];
        if (is_string($answer)) {
            array_push($lines, 'Sent once, it could not be run:', "  {$answer}", '', "Fix that in the scenario first, and run it: {$tla} php {$shown}{$project}");
        } else {
            [$status, $body, $location, $changed] = $answer;
            $body = trim((string) preg_replace('/\s+/', ' ', strip_tags((string) preg_replace('~<(style|script|head)\b.*?</\1>~is', '', $body))));
            $lines[] = "Sent once" . ($isLoggedIn ? ', with somebody logged in' : '') . ", it answers {$status}" . ($location === null ? '' : " to {$location}") . ($body === '' ? '.' : ': ' . (strlen($body) > 300 ? substr($body, 0, 297) . '...' : $body));
            if ($hasServers) {
                $lines[] = 'It asks another server: boot() of the scenario has what that one answers, which is made up. Correct it.';
            }
            $sends = $route['class'] !== null && in_array('send', array_column(Effect::flatten($effects->read($route['class'], $route['function'])), 'kind'), true);
            $lines[] = $changed === [] ? ($sends && $status < 300 ? 'It changed no table itself. It sends a job, which a worker does in the scenario too.' : 'It changed no table.') : 'It changed ' . implode(', ', $changed) . '.';
            array_push($lines, '', ...match (true) {
                ($status === 401 || $status === 403) && $signature !== null => ["  1. It wants the header {$signature[0]}, with a signature of the body. Make that as the application does, from the text of the body:", "     \$body = [...]; \$app->with(['{$signature[0]}' => hash_hmac(..., json_encode(\$body), ...)])->post(..., \$body);"],
                $status === 401 || $status === 403 || self::wantsLogin($answer) => ["  1. It wants somebody who is logged in, or who may do it: \$app->as(...) in the scenario, or a login request first."],
                $status === 404 => ['  1. Something that the request names is not there: give it a row in setUp(), or another number in the path.'],
                $status === 400 || $status === 422 => ['  1. The body or the rows in setUp() are not right yet: change them until the request does what it is for.'],
                $status >= 500 => ['  1. That is an error of the application, or of the rows in setUp(): see it with the run below.'],
                $status >= 409 => ['  1. The rows in setUp() do not let it do its work: change them until it does.'],
                $changed === [] && !$sends => ['  1. Two of a request that changes nothing cannot get in each other\'s way: change the rows in setUp() and the fields until it does what it is for.'],
                default => ['  1. If that is not what the request is for, change the rows in setUp() and the fields until it is.'],
            }, ...["  2. Run it: {$tla} php {$shown}{$project}", '     Two requests run in every order, and what they leave must be what one after the other would.', '  3. Say more in a rule of your own: the comment at the end of the file has one.']);
        }
        fwrite($this->stdout, implode("\n", $lines) . "\n");
        return 0;
    }

    /** @return array{int, string, ?string, list<string>}|string what the request answers, or why it could not be run */
    private static function ask(string $root, string $probe): array|string
    {
        [$report, $notes, $problem] = Routes::run($root, $probe);
        $why = array_values($report->alwaysRefused ?? [])[0][2] ?? null;
        foreach ($notes as $note) {
            if (str_starts_with($note, 'answer: ')) {
                $answer = json_decode(substr($note, 8), true)[0] ?? null;
                if ($answer !== null) {
                    $answer[1] = $answer[0] >= 500 && $why !== null && $why !== '' ? $why : $answer[1];
                    return $answer;
                }
            }
        }
        return $problem ?? (string) (array_key_first($report->exceptions ?? []) ?? 'It gave no answer');
    }

    /** @param array{int, string, ?string, list<string>} $answer */
    private static function wantsLogin(array $answer): bool
    {
        return in_array($answer[0], [401, 403], true) || ($answer[2] !== null && preg_match('~/(\w+/)?(log-?in|sign-?in|entrar|auth)\b~i', $answer[2]) === 1);
    }

    private static function findProject(string $path): ?string
    {
        $given = realpath($path);
        // An application without Composer is where it is said to be.
        if ($path !== '.' && $given !== false && is_dir($given) && !is_file("{$given}/composer.json") && array_filter(['', 'public/', 'web/', 'www/', 'htdocs/', 'html/', 'public_html/'], static fn (string $directory) => is_file("{$given}/{$directory}index.php")) !== []) {
            return $given;
        }
        for ($at = realpath($path); $at !== false; $at = dirname($at)) {
            if (is_file("{$at}/composer.json")) {
                return $at;
            }
            if (dirname($at) === $at) {
                break;
            }
        }
        return null;
    }

    /** The code of a whole application is read at once. */
    private static function allowMemory(): void
    {
        if (ini_get('memory_limit') !== '-1') {
            ini_set('memory_limit', '4G');
        }
    }

    private function fail(string $message): int
    {
        fwrite($this->stderr, "{$message}\n");
        return 1;
    }
}
