<?php

// The application as a whole, for scenarios that send it requests. The code of the framework and of its packages is
// the real one, from vendor/; what is modelled are its borders: the database, the queue, the cache, the clock.

namespace TlaPhp\Php {

final class App
{
    private mixed $user_ = null;
    /** @var array<string, string> */
    private array $headers_ = [];
    /** What its answers gave it to send again: an App is one browser. */
    private App\Cookies $cookies_;

    public function __construct()
    {
        $this->cookies_ = new App\Cookies();
    }
    private static ?App\Framework $framework_ = null;
    /** Whether this process had a request before, whose memory is gone. */
    private static bool $isUsed_ = false;

    /**
     * The same browser with somebody logged in: the identifier that the application knows users by, or the user itself.
     * For an application without a framework it is what its session has after a login: ['user_id' => 7].
     */
    public function as(string|int|array|object $user): self
    {
        $copy = clone $this;
        $copy->user_ = $user;
        $copy->cookies_ = new App\Cookies();
        return $copy;
    }
    public function with(array $headers): self
    {
        $copy = clone $this;
        $copy->headers_ = $headers + $copy->headers_;
        return $copy;
    }

    public function get(string $uri, array $headers = []): Answer { return $this->request('GET', $uri, null, $headers); }
    public function post(string $uri, array|string|null $body = null, array $headers = []): Answer { return $this->request('POST', $uri, $body, $headers); }
    public function put(string $uri, array|string|null $body = null, array $headers = []): Answer { return $this->request('PUT', $uri, $body, $headers); }
    public function patch(string $uri, array|string|null $body = null, array $headers = []): Answer { return $this->request('PATCH', $uri, $body, $headers); }
    public function delete(string $uri, array|string|null $body = null, array $headers = []): Answer { return $this->request('DELETE', $uri, $body, $headers); }
    /** As a form of a page sends it. */
    public function submit(string $uri, array $fields, string $method = 'POST', array $headers = []): Answer { return $this->request($method, $uri, http_build_query($fields), $headers + ['Content-Type' => 'application/x-www-form-urlencoded']); }

    public function request(string $method, string $uri, array|string|null $body = null, array $headers = []): Answer
    {
        $framework = self::framework_();
        $method = strtoupper($method);
        $answer = $framework->send($method, $uri, $body, $headers + $this->headers_, $this->user_, $this->cookies_);
        // The client has it, and what the application does after that is still to come.
        \TlaPhp\op('answer', "{$method} {$uri}", $answer->status, $answer->status < 400 ? null : $answer->summary_());
        $framework->finish();
        return $answer;
    }

    /** Runs a command of the application's console, as a process of its own. It throws what the command throws. */
    public function command(string $name, array $arguments = []): Output { return self::framework_()->command($name, $arguments); }

    private static ?\Closure $web_ = null;
    /**
     * What other servers answer to this process: a closure with the method, the address and the options of each request,
     * that gives an array (JSON), a text, or an Answer. Call it in boot() of the scenario to have it in every process.
     */
    public function http(\Closure $answers): self
    {
        self::$web_ = $answers;
        return $this;
    }
    /** In a test of the project no other server is there, but for those that the test plays itself. */
    public static function closeWeb_(): void
    {
        self::$web_ ??= static function (string $method, string $url): never {
            \TlaPhp\note('No other server answers: a request to ' . (parse_url($url, PHP_URL_HOST) ?: $url) . ' cannot connect');
            throw new App\NoAnswer(false, $url);
        };
    }

    /** @return array{int, string, array<string, string>} */
    public static function web_(string $method, string $url, array $options): array
    {
        if (self::$web_ === null) {
            \TlaPhp\invalid("The application sends {$method} {$url} to another server. Say what it answers, in boot() of the scenario: \$app->http(fn (\$method, \$url) => ['ok' => true])");
        }
        $answer = Model::ask_("send {$method} {$url}", fn () => (self::$web_)($method, $url, $options), fn (bool $isDone) => new App\NoAnswer($isDone, $url));
        if ($answer instanceof Answer) {
            return [$answer->status, $answer->body, array_change_key_case($answer->headers) + ['content-type' => json_validate($answer->body) ? 'application/json' : 'text/html']];
        }
        return is_string($answer) ? [200, $answer, ['content-type' => 'text/html']] : [200, json_encode($answer, JSON_THROW_ON_ERROR), ['content-type' => 'application/json']];
    }

    /** @return list<array<string, mixed>> what the application answers to, for `tla routes` */
    public static function routes(): array { return self::framework_()->routes(); }

    /** The class whose rows are in a table together with those of others, or in two tables, when the values do not say enough for a row of the table alone. */
    public static function classOf_(string $table, array $values): ?string
    {
        if (App\Frameworks::isLaravel() || \TlaPhp\version_of('symfony/http-kernel') === null) {
            return null;
        }
        self::$isUsed_ = true;
        return (self::$framework_ ??= App\Frameworks::find())->classOf($table, $values);
    }

    /** @return array{0: string, 1: array<string, mixed>, 2: array<string, mixed>, 3?: list<array{string, array<string, mixed>, array<string, mixed>}>}|null the table of a class, a row of it by column, what the class starts with, and the same for the tables of its parents, the first one first */
    public static function rowOf_(string $class, array $values): ?array
    {
        if (!str_contains($class, '\\')) {
            return null;
        }
        self::$isUsed_ = true;
        // This is no request: the application that the models of setUp() use goes on.
        return (self::$framework_ ??= App\Frameworks::find())->rowOf($class, $values);
    }

    /** A service of the application, as its container makes it for this process. */
    public function service(string $id): object { return self::framework_()->service($id); }

    /** The status of every answer so far, of all processes. */
    public static function answers(): array { return \TlaPhp\op('answers'); }

    /** A process begins. The models and facades of Laravel work without a request too, once it has started. */
    public static function begin_(bool $isFirst): void
    {
        if (App\Frameworks::isLaravel()) {
            (self::$framework_ = App\Frameworks::find())->app($isFirst);
        }
    }
    public static function laravel_(): object { return (self::$framework_ ??= App\Frameworks::find())->app(); }
    /** Why tables may be missing, for whoever does not find one. */
    public static string $unmade_ = '';
    public static function prepare_(): void
    {
        self::$framework_ ??= App\Frameworks::find();
        self::$framework_->declareTables();
    }
    private static function framework_(): App\Framework
    {
        if (self::$isUsed_) {
            // Each request is a process of its own for PHP.
            \PDO::leave_();
            \TlaPhp\forget_statics();
            self::$framework_ = null;
        }
        self::$isUsed_ = true;
        self::$framework_ ??= App\Frameworks::find();
        // To send a request that goes on without it would look as if all was well.
        if (self::$given_ !== [] && ($why = self::$framework_->refuses()) !== null) {
            \TlaPhp\unsupported($why);
        }
        return self::$framework_;
    }

    /** @var array<string, mixed> what #[Bind] of the scenario gives, by what it stands for */
    private static array $given_ = [];
    /** Takes what the scenario gives, for the container of the application, and says what there is. */
    public static function given_(?array $given = null): array
    {
        if ($given !== null) {
            // A class that is not installed is the given one already, wherever it is named.
            self::$given_ = array_filter($given, fn (mixed $one, string $wanted) => !is_string($one) || !class_exists($wanted) || (new \ReflectionClass($wanted))->getName() !== ltrim($one, '\\'), ARRAY_FILTER_USE_BOTH);
        }
        return self::$given_;
    }
}

final class Output
{
    public function __construct(public readonly int $code, public readonly string $text = '') {}
    public function isOk(): bool { return $this->code === 0; }
}

final class Answer
{
    public function __construct(public readonly int $status, public readonly string $body = '', public readonly array $headers = [], private readonly ?\Throwable $cause_ = null) {}
    public function json(): mixed { return json_decode($this->body, true); }
    public function header(string $name): ?string { return $this->headers[strtolower($name)] ?? null; }
    public function isOk(): bool { return $this->status < 400; }
    public function summary_(): string
    {
        if ($this->status >= 500 && $this->cause_ !== null) {
            for ($cause = $this->cause_; $cause->getPrevious() !== null; $cause = $cause->getPrevious());
            return $cause::class . ': ' . substr($cause->getMessage(), 0, 300) . ' (' . basename($cause->getFile()) . ':' . $cause->getLine() . ')';
        }
        $data = json_decode($this->body, true);
        $text = is_array($data) ? ($data['detail'] ?? $data['message'] ?? $data['error'] ?? $data['hydra:description'] ?? $data['title'] ?? null) : null;
        return is_string($text) ? substr($text, 0, 200) : (is_array($data) ? substr($this->body, 0, 200) : '');
    }
}
}

namespace TlaPhp\Php\App {

/** What is different from one framework to another. */
interface Framework
{
    /** @return list<array{method: string, path: string, name: string, code: string}> code is Class::method, when there is one; some have more, such as what logs in */
    public function routes(): array;
    public function send(string $method, string $uri, array|string|null $body, array $headers, string|int|array|object|null $user, Cookies $cookies): \TlaPhp\Php\Answer;
    /** What the application does after its answer was sent. */
    public function finish(): void;
    /** Why something that the scenario gives with #[Bind] does not reach the requests, or null when all of it does. */
    public function refuses(): ?string;
    public function service(string $id): object;
    public function command(string $name, array $arguments): \TlaPhp\Php\Output;
    /** Tells the model the tables that the application has. */
    public function declareTables(): void;
    /** @return array{string, array<string, mixed>, array<string, mixed>}|null for a class that only the framework knows the table of */
    public function rowOf(string $class, array $values): ?array;
}

final class Cookies
{
    /** @var array<string, string> */
    public array $all = [];
    /** What the pages of its session have in their forms. */
    public ?string $token = null;
}

abstract class Frameworks
{
    public static function isLaravel(): bool { return \TlaPhp\version_of('laravel/framework') !== null; }
    public static function find(): Framework
    {
        if (self::isLaravel()) {
            return new Laravel();
        }
        if (\TlaPhp\version_of('symfony/http-kernel') !== null) {
            return new Symfony();
        }
        return new Plain();
    }
}

/** An application without a framework that is known here: PHP runs the file that the web server would, with everything from the real code. */
final class Plain implements Framework
{
    private string $root;
    /** Where the web server looks for files. */
    private string $public;

    public function __construct()
    {
        $this->root = \TlaPhp\root();
        foreach (['public', 'web', 'www', 'htdocs', 'html', 'public_html', 'webroot', 'httpdocs', ''] as $directory) {
            if (is_file(rtrim("{$this->root}/{$directory}", '/') . '/index.php')) {
                $this->public = rtrim("{$this->root}/{$directory}", '/');
                return;
            }
        }
        $this->public = is_dir("{$this->root}/public") ? "{$this->root}/public" : $this->root;
    }

    public function refuses(): ?string
    {
        $given = array_key_first(\TlaPhp\Php\App::given_());
        return $given === null ? null : "#[Bind] gives a class instead of {$given}, and the application builds its services itself when it answers a request: call the service in the #[Process] method instead, or say with \$app->http() what another server answers";
    }

    public function routes(): array
    {
        $routes = $this->askRouter();
        foreach ($routes === [] ? \TlaPhp\pages($this->public) : [] as $file) {
            $routes[] = ['method' => 'ANY', 'path' => '/' . ($file === 'index.php' ? '' : $file), 'name' => '', 'code' => ltrim(substr("{$this->public}/{$file}", strlen($this->root)), '/')];
        }
        return $routes;
    }

    /** The routes of a framework: a request makes it build its router, which is asked then. */
    private function askRouter(): array
    {
        $routers = array_filter(Routers::NAMES, fn (string $class) => class_exists($class), ARRAY_FILTER_USE_KEY);
        if ($routers === []) {
            return [];
        }
        \TlaPhp\track(array_keys($routers));
        try {
            $answer = $this->send('GET', '/tla-php-asks-for-the-routes', null, [], null, new Cookies());
        } catch (\Throwable $error) {
            $answer = null;
        }
        foreach ($routers as $class => $method) {
            $found = Routers::{$method}(\TlaPhp\tracked($class), $this->root);
            if ($found !== []) {
                return $found;
            }
        }
        if (isset($error)) {
            throw $error;
        }
        return [];
    }

    /** @return array{string, string} the file that answers a path, and what is left of the path */
    private function locate(string $path): array
    {
        $path = rawurldecode($path);
        for ($at = rtrim($path, '/'), $rest = ''; ; $rest = strrchr($at, '/') . $rest, $at = substr($at, 0, (int) strrpos($at, '/'))) {
            if (str_ends_with($at, '.php') && is_file($this->public . $at)) {
                return [$at, $rest];
            }
            if (is_file("{$this->public}{$at}/index.php") && ($rest === '' || $at === '')) {
                return ["{$at}/index.php", $rest === '' ? ($at === '' ? '' : $path) : $rest];
            }
            if ($at === '') {
                \TlaPhp\invalid("Nothing answers {$path}: there is no such .php file in " . ltrim(substr($this->public, strlen($this->root)) . '/', '/') . ' and no index.php');
            }
        }
    }

    public function send(string $method, string $uri, array|string|null $body, array $headers, string|int|array|object|null $user, Cookies $cookies): \TlaPhp\Php\Answer
    {
        if ($user !== null && !is_array($user)) {
            \TlaPhp\invalid("How this application knows who is logged in is not known here. Give as() what its session has after a login, such as ['user_id' => 7], or log in with a request first");
        }
        Page::clear();
        $headers = array_change_key_case($headers);
        if (is_array($body)) {
            // A page without a framework is sent a form, unless something else is said.
            $isJson = str_contains($headers['content-type'] ?? (($headers['accept'] ?? '') === 'application/json' ? 'json' : ''), 'json');
            $headers += ['content-type' => $isJson ? 'application/json' : 'application/x-www-form-urlencoded'];
            $body = $isJson ? json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION) : http_build_query($body);
        }
        $path = (string) parse_url($uri, PHP_URL_PATH);
        $query = (string) parse_url($uri, PHP_URL_QUERY);
        [$script, $rest] = $this->locate($path === '' ? '/' : $path);
        $form = [];
        if ($method === 'POST' && is_string($body) && str_starts_with($headers['content-type'] ?? '', 'application/x-www-form-urlencoded')) {
            parse_str($body, $form);
        }
        $given = [];
        parse_str($query, $given);
        $server = [
            'DOCUMENT_ROOT' => $this->public, 'REMOTE_ADDR' => '127.0.0.1', 'REMOTE_PORT' => '50000', 'SERVER_SOFTWARE' => 'nginx/1.27', 'SERVER_PROTOCOL' => 'HTTP/1.1', 'SERVER_NAME' => 'localhost', 'SERVER_PORT' => '80', 'SERVER_ADDR' => '127.0.0.1',
            'REQUEST_SCHEME' => 'http', 'GATEWAY_INTERFACE' => 'CGI/1.1', 'REQUEST_URI' => $uri, 'REQUEST_METHOD' => $method, 'QUERY_STRING' => $query, 'SCRIPT_NAME' => $script, 'SCRIPT_FILENAME' => $this->public . $script, 'PHP_SELF' => $script . ($rest === '' ? '' : $rest),
            'HTTP_HOST' => 'localhost', 'HTTP_ACCEPT' => $headers['accept'] ?? '*/*', 'HTTP_USER_AGENT' => 'TLA-PHP', 'REQUEST_TIME' => time(), 'REQUEST_TIME_FLOAT' => (float) time(),
        ] + ($rest === '' ? [] : ['PATH_INFO' => $rest]);
        foreach ($headers as $name => $value) {
            $name = strtoupper(str_replace('-', '_', $name));
            $server[in_array($name, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $name : "HTTP_{$name}"] = $value;
        }
        if (is_string($body)) {
            $server += ['CONTENT_LENGTH' => (string) strlen($body)];
        }
        // Only session_start() tells what the cookie of the session is called.
        [Page::$known, Page::$browser] = [$user, $cookies];
        if ($cookies->all !== []) {
            $server['HTTP_COOKIE'] = implode('; ', array_map(fn (string $name, string $value) => "{$name}={$value}", array_keys($cookies->all), $cookies->all));
        }
        $_SERVER = $server;
        $_GET = $given;
        $_POST = $form;
        $_COOKIE = $cookies->all;
        $_REQUEST = $form + $given;
        $_FILES = [];
        Page::$sent = [INPUT_GET => $given, INPUT_POST => $form, INPUT_COOKIE => $cookies->all, INPUT_SERVER => $server];
        \TlaPhp\set_input((string) $body);
        [$text, $thrown, , $caught] = $this->run($this->public . $script);
        if ($thrown !== null && Page::$status === 200) {
            Page::$status = 500;
        }
        $answered = [];
        foreach (Page::$headers as [$name, $value]) {
            $name = strtolower($name);
            if ($name === 'set-cookie') {
                $this->keep($value, $cookies);
            }
            $answered[$name] = isset($answered[$name]) ? "{$answered[$name]}, {$value}" : $value;
        }
        return new \TlaPhp\Php\Answer(Page::$status, $method === 'HEAD' ? '' : $text, $answered + ['content-type' => 'text/html; charset=UTF-8'], $thrown ?? $caught);
    }

    /** @return array{string, ?\Throwable, int, ?\Throwable} what it wrote, what nobody caught, how it ended, and the last exception that it caught */
    private function run(string $file): array
    {
        $result = \TlaPhp\run_page($file, dirname($file));
        // PHP closes the session that the program left open, and then its connections.
        Page::send();
        Page::save();
        \PDO::leave_();
        return $result;
    }

    /** What the browser does with a cookie. */
    private function keep(string $header, Cookies $cookies): void
    {
        [$pair, $rest] = explode(';', $header, 2) + [1 => ''];
        [$name, $value] = explode('=', $pair, 2) + [1 => ''];
        if (preg_match('/max-age=(-?\d+)/i', $rest, $match) === 1 ? (int) $match[1] <= 0 : (preg_match('/expires=([^;]+)/i', $rest, $match) === 1 && strtotime($match[1]) <= time())) {
            unset($cookies->all[$name]);
        } else {
            $cookies->all[$name] = rawurldecode($value);
        }
    }

    public function finish(): void {}

    /** What the application itself made of an exception that ended its last command. */
    private ?\Throwable $caught = null;
    private static function shorten(string $text): string { return substr(trim(preg_replace('/\e\[[\d;]*m|\s+/', ' ', $text)), 0, 400); }

    /** A file of the project that is run on the command line. */
    public function command(string $name, array $arguments): \TlaPhp\Php\Output
    {
        $file = "{$this->root}/{$name}";
        if (!is_file($file)) {
            \TlaPhp\invalid("There is no file {$name} in the project to run on the command line");
        }
        Page::clear();
        [Page::$known, Page::$browser] = [null, null];
        $words = [$name];
        foreach ($arguments as $key => $value) {
            foreach (is_array($value) ? $value : [$value] as $one) {
                if ($one !== false && $one !== null) {
                    $words[] = is_int($key) ? (string) $one : ($one === true ? $key : "{$key}={$one}");
                }
            }
        }
        $_SERVER = ['argv' => $words, 'argc' => count($words), 'SCRIPT_NAME' => $name, 'SCRIPT_FILENAME' => $name, 'PHP_SELF' => $name, 'REQUEST_TIME' => time(), 'REQUEST_TIME_FLOAT' => (float) time()] + $_ENV;
        $_GET = $_POST = $_COOKIE = $_REQUEST = $_FILES = [];
        Page::$sent = [INPUT_GET => [], INPUT_POST => [], INPUT_COOKIE => [], INPUT_SERVER => $_SERVER];
        [$text, $thrown, $code, $this->caught] = \TlaPhp\run_page($file, $this->root, ['argv' => $words, 'argc' => count($words)]);
        \PDO::leave_();
        if ($thrown !== null) {
            throw $thrown;
        }
        // The first line says which program runs the file: PHP does not print it.
        return new \TlaPhp\Php\Output($code, str_starts_with($text, '#!') ? substr($text, (int) strpos($text . "\n", "\n") + 1) : $text);
    }

    public function service(string $id): object { \TlaPhp\invalid("This application has no container that is known here, so there is no service {$id}: send a request or run a command"); }
    /** The console of each framework, with what makes the tables, and where the migrations are. Without them the scenario says the tables, with Model::schema(). */
    private const MIGRATIONS = [
        ['spark', ['migrate', '--all'], 'app/Database/Migrations'],
        ['bin/cake.php', ['migrations', 'migrate', '--no-lock'], 'config/Migrations'],
        ['yii', ['migrate/up', '--interactive=0'], 'migrations'],
    ];
    public function declareTables(): void
    {
        foreach (self::MIGRATIONS as [$console, $words, $directory]) {
            if (!is_file("{$this->root}/{$console}") || (glob("{$this->root}/{$directory}/*.php") ?: []) === []) {
                continue;
            }
            $why = null;
            $unknown = \TlaPhp\attempt(function () use ($console, $words, &$why): void {
                try {
                    $output = $this->command($console, $words);
                    // What a console writes to STDERR is not in its output: its exception says the same.
                    $why = $output->code === 0 ? null : (trim($output->text) !== '' ? $output->text : ($this->caught?->getMessage() ?? "{$console} ended with {$output->code}"));
                } catch (\Throwable $thrown) {
                    $why = $thrown->getMessage();
                }
            });
            $why = $unknown ?? $why;
            if ($why !== null) {
                \TlaPhp\note("WARNING: the migrations of the application did not all run, so tables may be missing: " . self::shorten($why) . '. Model::schema() in setUp() can say them');
            }
            // Its constants and what it loaded are of that command alone.
            \PDO::leave_();
            \TlaPhp\forget_statics();
            \TlaPhp\Php\App::$unmade_ = $why === null ? '' : '. The migrations did not all run: ' . self::shorten($why);
            return;
        }
    }
    public function rowOf(string $class, array $values): ?array
    {
        // Of a model of CodeIgniter, a table of CakePHP, or an active record of Yii 3, which say it in different ways.
        if (!class_exists($class) && str_starts_with($class, 'app\\') && is_file($file = $this->root . '/' . str_replace('\\', '/', substr($class, 4)) . '.php')) {
            // Yii 2 finds the classes of an application itself, once it has started.
            require_once $file;
        }
        if (!class_exists($class) || method_exists($class, 'getTable')) {
            return null;
        }
        if (method_exists($class, 'tableName')) {
            $method = new \ReflectionMethod($class, 'tableName');
            return [trim($method->isStatic() ? $class::tableName() : (new \ReflectionClass($class))->newInstanceWithoutConstructor()->tableName(), '{}%'), $values, []];
        }
        if (property_exists($class, 'table')) {
            $default = (new \ReflectionProperty($class, 'table'))->getDefaultValue();
            return is_string($default) && $default !== '' ? [$default, $values, []] : null;
        }
        if (preg_match('/([^\\\\]+)Table$/', $class, $match) === 1 && class_exists('Cake\Utility\Inflector')) {
            return [\Cake\Utility\Inflector::underscore($match[1]), $values, []];
        }
        return null;
    }
}

/** What the routers of the other frameworks know, in one form. */
abstract class Routers
{
    /** The class of the router, or of what has it, and who reads it. */
    public const NAMES = [
        'Mezzio\Router\RouteCollector' => 'ofMezzio', 'Slim\Routing\RouteCollector' => 'ofSlim', 'CodeIgniter\Router\RouteCollection' => 'ofCodeIgniter', 'Cake\Routing\RouteCollection' => 'ofCake',
        'Yiisoft\Router\RouteCollection' => 'ofYii3', 'yii\web\Application' => 'ofYii2', 'Laminas\ServiceManager\ServiceManager' => 'ofLaminas',
    ];

    /** One route, or more when a part of its path is optional. */
    private static function add(array &$routes, array|string|null $methods, string $path, mixed $code, string $name = ''): void
    {
        $code = is_array($code) ? implode('::', array_map(fn ($part) => is_object($part) ? $part::class : (string) $part, array_values($code))) : (is_object($code) ? ($code instanceof \Closure ? 'Closure' : $code::class . '::__invoke') : (string) $code);
        $paths = [$path];
        while (preg_match('/^(.*?)\[([^\[\]]*)\](.*)$/', $paths[count($paths) - 1], $match) === 1) {
            $paths[count($paths) - 1] = $match[1] . $match[3];
            $paths[] = $match[1] . $match[2] . $match[3];
        }
        foreach ((array) ($methods === null || $methods === [] ? 'ANY' : $methods) as $method) {
            if (in_array(strtoupper($method), ['HEAD', 'OPTIONS'], true)) {
                continue;
            }
            foreach ($paths as $one) {
                $routes[] = ['method' => strtoupper($method), 'path' => '/' . trim($one, '/'), 'name' => $name, 'code' => $code];
            }
        }
    }

    /** {id:[0-9]+} is {id}: braces may be inside of the pattern. */
    private static function simplify(string $path): string { return preg_replace('/\{\s*(\w+)\s*:(?:[^{}]|\{[^{}]*\})*\}/', '{$1}', $path); }

    public static function ofSlim(array $routers): array
    {
        $routes = [];
        foreach ($routers as $router) {
            foreach ($router->getRoutes() as $route) {
                $code = $route->getCallable();
                self::add($routes, $route->getMethods(), self::simplify($route->getPattern()), is_string($code) ? str_replace('::::', '::', preg_replace('/(?<!:):(?!:)/', '::', $code)) : $code, (string) $route->getName());
            }
        }
        return $routes;
    }

    public static function ofMezzio(array $routers): array
    {
        $routes = [];
        foreach ($routers as $router) {
            foreach ($router->getRoutes() as $route) {
                self::add($routes, $route->allowsAnyMethod() ? null : $route->getAllowedMethods(), self::simplify($route->getPath()), self::nameOf($route->getMiddleware()), $route->getName());
            }
        }
        return $routes;
    }

    /** The last of a pipeline is what answers. */
    private static function nameOf(object $middleware): string
    {
        $read = fn (string $property) => \Closure::bind(fn () => $this->{$property} ?? null, $middleware, $middleware::class)();
        if ($middleware instanceof \Mezzio\Middleware\LazyLoadingMiddleware) {
            return $read('middlewareName');
        }
        if ($middleware instanceof \Laminas\Stratigility\MiddlewarePipe) {
            $last = null;
            foreach ($read('pipeline') ?? [] as $one) {
                $last = $one;
            }
            return $last === null ? '' : self::nameOf($last);
        }
        if ($middleware instanceof \Laminas\Stratigility\Middleware\RequestHandlerMiddleware) {
            return $read('handler')::class;
        }
        return $middleware::class;
    }

    public static function ofYii3(array $routers): array
    {
        $routes = [];
        foreach ($routers as $router) {
            foreach ($router->getRoutes() as $route) {
                $actions = $route->getData('enabledMiddlewares');
                $code = $actions === [] ? '' : $actions[count($actions) - 1];
                self::add($routes, $route->getData('methods'), self::simplify($route->getData('pattern')), $code, $route->getData('name'));
            }
            if ($routes !== []) {
                break;
            }
        }
        return $routes;
    }

    public static function ofCodeIgniter(array $routers): array
    {
        $routes = [];
        $known = [];
        foreach ($routers as $router) {
            foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE', '*'] as $method) {
                foreach ($router->getRoutes($method, false) as $path => $code) {
                    $names = [];
                    if (is_string($code)) {
                        [$code, $given] = explode('/', $code, 2) + [1 => ''];
                        $code = ltrim($code, '\\');
                        if (str_contains($code, '::') && method_exists(...explode('::', $code))) {
                            $names = array_map(fn ($parameter) => $parameter->getName(), (new \ReflectionMethod(...explode('::', $code)))->getParameters());
                        }
                    }
                    $at = 0;
                    $path = preg_replace_callback('/\((?:[^()]|\([^()]*\))*\)/', function () use ($names, &$at): string { $name = $names[$at] ?? 'p' . ($at + 1); $at++; return "{{$name}}"; }, $path);
                    if (!isset($known["{$method} {$path}"])) {
                        $known["{$method} {$path}"] = true;
                        self::add($routes, $method === '*' ? null : $method, $path, $code);
                    }
                }
            }
        }
        return $routes;
    }

    public static function ofCake(array $routers, string $root): array
    {
        $routes = [];
        foreach ($routers as $router) {
            foreach ($router->routes() as $route) {
                $about = $route->defaults;
                $namespace = isset($about['plugin']) ? str_replace('/', '\\', $about['plugin']) : \Cake\Core\Configure::read('App.namespace', 'App');
                $prefix = isset($about['prefix']) ? str_replace('/', '\\', $about['prefix']) . '\\' : '';
                $path = rtrim(preg_replace('/(?<=\/):(\w+)/', '{$1}', $route->template), '*/');
                $isOpen = isset($about['controller']) === false;
                $directory = "{$root}/src/Controller/" . str_replace('\\', '/', $prefix);
                // {controller}/{action} stands for each of them.
                $controllers = !$isOpen ? [$about['controller']] : (isset($about['plugin']) || !is_dir($directory) ? [] : array_map(fn (string $file) => substr(basename($file), 0, -14), glob("{$directory}*Controller.php")));
                foreach ($controllers as $controller) {
                    $class = "{$namespace}\\Controller\\{$prefix}{$controller}Controller";
                    if (!class_exists($class)) {
                        continue;
                    }
                    $actions = [$about['action'] ?? 'index'];
                    if (str_contains($path, '{action}')) {
                        $actions = [];
                        foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                            if ($method->getDeclaringClass()->getName() === $class && preg_match('/^(__|before|after|initialize$)/', $method->getName()) !== 1) {
                                $actions[] = $method->getName();
                            }
                        }
                    }
                    foreach ($actions as $action) {
                        $full = strtr($path, ['{controller}' => \Cake\Utility\Inflector::dasherize($controller), '{action}' => \Cake\Utility\Inflector::dasherize($action)]);
                        if (str_ends_with($route->template, '*') && method_exists($class, $action)) {
                            foreach ((new \ReflectionMethod($class, $action))->getParameters() as $parameter) {
                                $full .= "/{{$parameter->getName()}}";
                            }
                        }
                        self::add($routes, $about['_method'] ?? null, $full, "{$class}::{$action}", (string) ($route->options['_name'] ?? ''));
                    }
                }
            }
        }
        return $routes;
    }

    public static function ofYii2(array $applications): array
    {
        $routes = [];
        foreach ($applications as $application) {
            $actions = self::actionsOfYii($application);
            $manager = $application->getUrlManager();
            $named = [];
            foreach ($manager->enablePrettyUrl ? self::rulesOfYii($manager->rules) : [] as $rule) {
                $path = preg_replace('/<(\w+)(?::(?:[^<>]|<[^<>]*>)*)?>/', '{$1}', trim($rule->name, '/'));
                $code = $actions[trim($rule->route, '/')] ?? null;
                $found = $code !== null ? [$path => $code] : [];
                if ($code === null && str_contains($rule->route, '<')) {
                    // <controller>/<action> stands for each of them.
                    $pattern = '~^' . preg_replace('/\\\\?<(\w+)\\\\?>/', '(?P<$1>[\w-]+)', preg_quote(trim($rule->route, '/'), '~')) . '$~';
                    foreach ($actions as $route => $one) {
                        if (@preg_match($pattern, $route, $match) === 1) {
                            $found[strtr($path, array_combine(array_map(fn ($name) => "{{$name}}", array_filter(array_keys($match), is_string(...))), array_filter($match, is_string(...), ARRAY_FILTER_USE_KEY)))] = $one;
                        }
                    }
                }
                foreach ($found as $path => $one) {
                    self::add($routes, $rule->verb, $path, $one);
                    $named[$one] = true;
                }
            }
            foreach ($manager->enablePrettyUrl && $manager->enableStrictParsing ? [] : $actions as $route => $code) {
                if (!isset($named[$code])) {
                    $query = implode('&', array_map(fn ($parameter) => "{$parameter->getName()}={{$parameter->getName()}}", str_contains($code, '::') ? array_filter((new \ReflectionMethod(...explode('::', $code)))->getParameters(), fn ($parameter) => !$parameter->isOptional()) : []));
                    $routes[] = ['method' => 'ANY', 'path' => ($manager->enablePrettyUrl ? "/{$route}" . ($query === '' ? '' : "?{$query}") : "/index.php?{$manager->routeParam}={$route}" . ($query === '' ? '' : "&{$query}")), 'name' => '', 'code' => $code];
                }
            }
            if ($routes !== []) {
                break;
            }
        }
        return $routes;
    }

    private static function rulesOfYii(array $rules): array
    {
        $flat = [];
        foreach ($rules as $rule) {
            if ($rule instanceof \yii\web\UrlRule) {
                $flat[] = $rule;
            } elseif ($rule instanceof \yii\web\CompositeUrlRule) {
                $inner = \Closure::bind(fn () => $this->rules, $rule, $rule::class)();
                foreach ($inner as $one) {
                    array_push($flat, ...self::rulesOfYii(is_array($one) ? $one : [$one]));
                }
            }
        }
        return $flat;
    }

    /** @return array<string, string> the actions of a module, by their route */
    private static function actionsOfYii(object $module, string $before = ''): array
    {
        $actions = [];
        $controllers = [];
        $directory = $module->getControllerPath();
        foreach (is_dir($directory) ? \TlaPhp\class_files($directory) : [] as $file) {
            if (str_ends_with($file, 'Controller.php')) {
                $short = substr($file, 0, -4);
                $parts = explode('/', substr($short, 0, -10));
                $parts[count($parts) - 1] = \yii\helpers\Inflector::camel2id($parts[count($parts) - 1]);
                $controllers[implode('/', $parts)] = $module->controllerNamespace . '\\' . str_replace('/', '\\', $short);
            }
        }
        foreach ($module->controllerMap as $id => $class) {
            $controllers[$id] = is_array($class) ? $class['class'] ?? $class['__class'] : $class;
        }
        foreach ($controllers as $id => $class) {
            if (!is_string($class) || !class_exists($class) || (new \ReflectionClass($class))->isAbstract()) {
                continue;
            }
            foreach (get_class_methods($class) as $method) {
                if (preg_match('/^action[A-Z]/', $method) === 1) {
                    $actions["{$before}{$id}/" . \yii\helpers\Inflector::camel2id(substr($method, 6))] = "{$class}::{$method}";
                }
            }
            if (method_exists($class, 'actions')) {
                try {
                    foreach ((new $class($id, $module))->actions() as $name => $action) {
                        $actions["{$before}{$id}/{$name}"] ??= (is_array($action) ? $action['class'] ?? $action['__class'] : $action) . '::run';
                    }
                } catch (\Throwable) {
                    // Its actions are in no list, and its own methods are.
                }
            }
        }
        foreach (array_keys($module->getModules()) as $id) {
            if (!in_array($id, ['debug', 'gii'], true) && ($inner = $module->getModule($id)) !== null) {
                $actions += self::actionsOfYii($inner, "{$before}{$id}/");
            }
        }
        return $actions;
    }

    public static function ofLaminas(array $managers): array
    {
        $routes = [];
        foreach ($managers as $manager) {
            $config = $manager->has('config') ? $manager->get('config') : [];
            if (isset($config['router']['routes'])) {
                self::readLaminas($routes, $config['router']['routes'], '', [], [], null, $config['controllers']['aliases'] ?? [], $config['controllers']['invokables'] ?? []);
                break;
            }
        }
        return $routes;
    }

    private static function readLaminas(array &$routes, array $tree, string $before, array $defaults, array $constraints, ?array $methods, array $aliases, array $invokables): void
    {
        foreach ($tree as $name => $route) {
            if (!is_array($route)) {
                continue;
            }
            $options = $route['options'] ?? [];
            $path = $before . ($options['route'] ?? ($options['spec'] ?? ''));
            $about = ($options['defaults'] ?? []) + $defaults;
            $limits = ($options['constraints'] ?? []) + $constraints;
            $verbs = isset($options['verb']) ? array_map(trim(...), explode(',', $options['verb'])) : $methods;
            if (isset($route['child_routes'])) {
                self::readLaminas($routes, $route['child_routes'], $path, $about, $limits, $verbs, $aliases, $invokables);
            }
            if ((isset($route['child_routes']) && !($route['may_terminate'] ?? false)) || !isset($about['controller'])) {
                continue;
            }
            $class = $about['controller'];
            $class = isset($about['__NAMESPACE__']) && !str_contains($class, '\\') ? "{$about['__NAMESPACE__']}\\{$class}" : $class;
            $class = $aliases[$class] ?? $class;
            $class = $invokables[$class] ?? $class;
            $path = preg_replace('/:(\w+)(?:\{[^{}]*\})?/', '{$1}', $path);
            if (!class_exists($class)) {
                self::add($routes, $verbs, $path, '', (string) $name);
                continue;
            }
            if (is_a($class, \Laminas\Mvc\Controller\AbstractRestfulController::class, true) && !isset($about['action']) && !str_contains($path, '{action}')) {
                $isOne = preg_match('/\{\w+\}/', $path) === 1;
                foreach (['GET' => ['getList', 'get'], 'POST' => ['create', null], 'PUT' => ['replaceList', 'update'], 'PATCH' => ['patchList', 'patch'], 'DELETE' => ['deleteList', 'delete']] as $verb => [$ofAll, $ofOne]) {
                    foreach ([$ofAll => preg_replace('/\[[^\[\]]*\{\w+\}\]/', '', $path), $ofOne ?? '' => $isOne ? str_replace(['[', ']'], '', $path) : null] as $method => $full) {
                        if ($full !== null && $method !== '' && method_exists($class, $method) && (new \ReflectionMethod($class, $method))->getDeclaringClass()->getName() !== \Laminas\Mvc\Controller\AbstractRestfulController::class && ($verbs === null || in_array($verb, $verbs, true)) && (preg_match('/\{\w+\}/', $full) === 1) === ($method === $ofOne)) {
                            self::add($routes, $verb, $full, "{$class}::{$method}", (string) $name);
                        }
                    }
                }
                continue;
            }
            $actions = [$about['action'] ?? 'index'];
            if (str_contains($path, '{action}')) {
                $actions = isset($limits['action']) && preg_match('/^[\w|-]+$/', $limits['action']) === 1 ? explode('|', $limits['action']) : array_map(fn (string $method) => strtolower(preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '-', substr($method, 0, -6))), array_filter(get_class_methods($class), fn (string $method) => str_ends_with($method, 'Action') && !in_array($method, ['notFoundAction', 'indexAction', 'getMethodFromAction'], true)));
            }
            if (preg_match('/^(.*)\[([^\[\]]*\{action\}.*)\]$/', $path, $optional) === 1) {
                // Without it, it is the usual one.
                self::add($routes, $verbs, $optional[1], "{$class}::" . ($about['action'] ?? 'index') . 'Action', (string) $name);
                $path = $optional[1] . $optional[2];
            }
            foreach ($actions as $action) {
                self::add($routes, $verbs, str_replace('{action}', $action, $path), "{$class}::" . lcfirst(str_replace(' ', '', ucwords(str_replace(['.', '-', '_'], ' ', $action)))) . 'Action', (string) $name);
            }
        }
    }
}

final class Symfony implements Framework
{
    private object $container;
    private object $kernel;
    private ?object $request = null;
    private ?object $response = null;

    public function __construct()
    {
        [$file, $class, $directory, $environment, $isDebug, $kernel] = \TlaPhp\symfony_container();
        include_once $file;
        // What the file beside it gives, with the time of the build left out: it is another one after each cache:clear.
        $this->container = new $class(['container.build_hash' => 'tla', 'container.build_id' => 'tla', 'container.build_time' => 0, 'container.runtime_mode' => 'web=1'], $directory);
        $this->kernel = new $kernel($environment, $isDebug);
        $container = $this->container;
        $this->useGiven($directory);
        $container->set('kernel', $this->kernel);
        \Closure::bind(function () use ($container): void {
            $this->initializeBundles();
            $this->container = $container;
        }, $this->kernel, $this->kernel::class)();
        $this->useModel();
        $this->kernel->boot();
    }

    /** The database that the model has takes the place of one that it has not. */
    private function useModel(): void
    {
        $isPostgres = \TlaPhp\Php\Db::isPostgres();
        foreach ($this->container->hasParameter('doctrine.connections') ? $this->container->getParameter('doctrine.connections') : [] as $id) {
            $connection = $this->container->get($id);
            if (!in_array($connection->getParams()['driver'] ?? '', ['pdo_sqlite', 'sqlite3'], true)) {
                continue;
            }
            \TlaPhp\note('The database of the application is SQLite, which lets one process write at a time and is not modelled: it runs on ' . ($isPostgres ? 'PostgreSQL' : 'MySQL') . ' here, as #[Scenario(database: ...)] says');
            $params = ['driver' => $isPostgres ? 'pdo_pgsql' : 'pdo_mysql', 'host' => 'db', 'dbname' => 'app', 'user' => 'app', 'password' => '', 'serverVersion' => $isPostgres ? '16' : '8.4.0', 'charset' => $isPostgres ? 'utf8' : 'utf8mb4'];
            $driver = \Doctrine\DBAL\DriverManager::getConnection($params, $connection->getConfiguration())->getDriver();
            \Closure::bind(function () use ($params, $driver): void {
                $this->params = $params + array_diff_key($this->params, ['path' => 1, 'memory' => 1, 'url' => 1]);
                // Before DBAL 4 it had another name.
                property_exists($this, 'driver') ? $this->driver = $driver : $this->_driver = $driver;
            }, $connection, \Doctrine\DBAL\Connection::class)();
        }
    }

    private ?string $refused = null;
    public function refuses(): ?string { return $this->refused; }

    /** What the scenario gives with #[Bind]: the container is compiled, so a class stands for another one where the container makes that. */
    private function useGiven(string $directory): void
    {
        foreach (\TlaPhp\Php\App::given_() as $wanted => $given) {
            if (preg_match('/^%env\((.+)\)%$/', $wanted, $match) === 1) {
                \Closure::bind(function () use ($match, $given): void { $this->envCache[$match[1]] = $given; }, $this->container, \Symfony\Component\DependencyInjection\Container::class)();
                continue;
            }
            $this->refused ??= match (true) {
                !class_exists($wanted) && !interface_exists($wanted) => "#[Bind('{$wanted}', ...)] cannot reach a request: the container of the application is built already, and has the value in it. Bind the class that uses it",
                !is_string($given) || !class_exists($given) => "#[Bind({$wanted}::class, ...)] needs the name of a class to reach a request, since the container of the application makes the object",
                default => \TlaPhp\stand_in($directory, $wanted, $given),
            };
        }
    }

    /** @return list<array{string, string, list<string>, array<string, mixed>}> name, path, methods and defaults */
    private function loadedRoutes(): array
    {
        $routes = [];
        foreach ($this->container->get('router')->getRouteCollection()->all() as $name => $route) {
            $routes[] = [$name, $route->getPath(), $route->getMethods(), $route->getDefaults()];
        }
        return $routes;
    }

    /**
     * The same from what the router has in the cache for the requests: a large application takes long to read all of its routes again.
     *
     * @return list<array{string, string, list<string>, array<string, mixed>}>|null
     */
    private function warmedRoutes(): ?array
    {
        $directory = $this->container->getParameter('kernel.cache_dir');
        if (!is_file("{$directory}/url_generating_routes.php") || !is_file("{$directory}/url_matching_routes.php")) {
            return null;
        }
        $paths = [];
        foreach (require "{$directory}/url_generating_routes.php" as $name => $route) {
            // Its parts are there from the last to the first.
            $path = '';
            foreach (array_reverse($route[3] ?? []) as $part) {
                $path .= $part[0] === 'text' ? $part[1] : $part[1] . '{' . $part[3] . '}';
            }
            $paths[$name] = $path === '' ? '/' : $path;
        }
        $found = [];
        [, $static, , $dynamic] = require "{$directory}/url_matching_routes.php";
        foreach ([...array_values($static), ...array_values($dynamic)] as $same) {
            foreach ($same as $route) {
                $name = $route[0]['_route'] ?? null;
                if ($name !== null && isset($paths[$name])) {
                    $found[$name] = [$name, $paths[$name], array_map(strval(...), array_keys($route[2] ?? [])), $route[0]];
                }
            }
        }
        // In the order in which the application has them.
        return array_values(array_replace(array_intersect_key($paths, $found), $found));
    }

    public function routes(): array
    {
        $routes = [];
        foreach ($this->warmedRoutes() ?? $this->loadedRoutes() as [$name, $path, $methods, $defaults]) {
            $code = $defaults['_controller'] ?? null;
            $about = [];
            $resource = $defaults['_api_resource_class'] ?? null;
            if ($resource !== null) {
                // Who answers it is in the attributes of the resource, which `tla routes` reads: to ask API Platform would load all resources.
                $about = ['resource' => $resource, 'operation' => $defaults['_api_operation_name'] ?? null];
                $code = $resource;
            }
            foreach ($methods ?: ['ANY'] as $method) {
                $routes[] = ['method' => $method, 'path' => preg_replace('/\.\{_format\}$/', '', $path), 'name' => $name, 'code' => is_array($code) ? implode('::', $code) : (string) $code] + $about;
            }
        }
        return $routes;
    }

    public function send(string $method, string $uri, array|string|null $body, array $headers, string|int|array|object|null $user, Cookies $cookies): \TlaPhp\Php\Answer
    {
        if (is_array($user)) {
            \TlaPhp\invalid('as() takes the user, or the name that the application finds it by: what is in the session is for applications without a framework');
        }
        $server = [];
        $headers = array_change_key_case($headers);
        if (is_array($body)) {
            $headers += ['content-type' => $this->contentType($method, $uri)];
            $body = json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        }
        $headers += ['accept' => $this->accepted()];
        foreach ($headers as $name => $value) {
            $name = strtoupper(str_replace('-', '_', $name));
            $server[in_array($name, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $name : "HTTP_{$name}"] = $value;
        }
        $fields = [];
        if (is_string($body) && str_starts_with($headers['content-type'] ?? '', 'application/x-www-form-urlencoded')) {
            parse_str($body, $fields);
        }
        $request = \Symfony\Component\HttpFoundation\Request::create($uri, $method, $fields, $cookies->all, [], $server, $body);
        if ($user !== null) {
            $this->logIn($request, $user, $cookies);
        }
        $this->request = $request;
        // What the answer of an error does not tell.
        \TlaPhp\watch('Symfony\Component\HttpKernel\HttpKernel', 'handleThrowable');
        $this->response = $this->kernel->handle($request);
        foreach ($this->response->headers->getCookies() as $cookie) {
            if ($cookie->isCleared()) {
                unset($cookies->all[$cookie->getName()]);
            } else {
                $cookies->all[$cookie->getName()] = (string) $cookie->getValue();
            }
        }
        $given = [];
        foreach ($this->response->headers->all() as $name => $values) {
            $given[$name] = implode(', ', $values);
        }
        return new \TlaPhp\Php\Answer($this->response->getStatusCode(), (string) $this->response->getContent(), $given, \TlaPhp\watched(0));
    }

    public function finish(): void
    {
        $this->kernel->terminate($this->request, $this->response);
    }

    public function command(string $name, array $arguments): \TlaPhp\Php\Output
    {
        $console = new \Symfony\Bundle\FrameworkBundle\Console\Application($this->kernel);
        $console->setAutoExit(false);
        $console->setCatchExceptions(false);
        // As it is typed: a number is a position, and a name an option or an argument.
        $words = ['bin/console', $name];
        foreach ($arguments as $key => $value) {
            $isOption = is_string($key) && str_starts_with($key, '-');
            foreach (is_array($value) ? $value : [$value] as $one) {
                if ($one !== false && $one !== null) {
                    $words[] = !$isOption ? (string) $one : ($one === true ? $key : "{$key}={$one}");
                }
            }
        }
        $input = new \Symfony\Component\Console\Input\ArgvInput($words);
        $input->setInteractive(false);
        $output = new \Symfony\Component\Console\Output\BufferedOutput();
        $code = $console->run($input, $output);
        return new \TlaPhp\Php\Output($code, $output->fetch());
    }

    public function service(string $id): object
    {
        return $this->container->has($id) ? $this->container->get($id) : $this->hidden($id) ?? \TlaPhp\invalid("The container of the application has no service {$id}, or it is private and was put into the only one that uses it");
    }

    /** A service that is private: the container still has it, unless only one other used it. */
    private function hidden(string $id): ?object
    {
        $method = 'get' . strtr(ucwords(strtr($id, ['_' => ' ', '.' => '_ ', '\\' => '_ '])), [' ' => '']) . 'Service';
        return \Closure::bind(function () use ($id, $method): ?object {
            if (isset($this->services[$id]) || isset($this->privates[$id])) {
                return $this->services[$id] ?? $this->privates[$id];
            }
            if (method_exists($this, $method)) {
                return self::{$method}($this);
            }
            return is_file("{$this->containerDir}/{$method}.php") ? $this->load($method) : null;
        }, $this->container, $this->container::class)();
    }

    /** What a client of the application sends: API Platform refuses what its configuration does not name. */
    private function contentType(string $method, string $uri): string
    {
        if (!$this->container->hasParameter('api_platform.formats')) {
            return 'application/json';
        }
        $formats = $method === 'PATCH' ? $this->container->getParameter('api_platform.patch_formats') : $this->container->getParameter('api_platform.formats');
        $types = array_merge(...array_values($formats));
        return in_array('application/json', $types, true) ? 'application/json' : $types[0] ?? 'application/json';
    }
    private function accepted(): string
    {
        return $this->container->hasParameter('api_platform.formats') ? $this->contentType('GET', '') : 'application/json';
    }

    /** The user is known before the request comes to the firewall, as after a login or with a valid token. */
    private function logIn(object $request, string|object $user, Cookies $cookies): void
    {
        $config = $this->findFirewalls()?->getFirewallConfig($request);
        if ($config === null || !$config->isSecurityEnabled()) {
            \TlaPhp\invalid("No firewall of config/packages/security.yaml looks at {$request->getPathInfo()}, so nobody can be logged in there");
        }
        $name = $this->container->hasParameter('session.storage.options') ? $this->container->getParameter('session.storage.options')['name'] ?? 'PHPSESSID' : 'PHPSESSID';
        if (!$config->isStateless() && isset($cookies->all[$name])) {
            return;
        }
        if (is_string($user)) {
            $provider = $config->getProvider() === null ? null : $this->hidden($config->getProvider());
            if ($provider === null) {
                \TlaPhp\invalid("The firewall {$config->getName()} has no user provider that can be reached: give as() the user itself, or send a token with with()");
            }
            $user = $provider->loadUserByIdentifier($user);
        }
        $token = new \Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken($user, $config->getName(), $user->getRoles());
        if (!$config->isStateless()) {
            // As a login before: the session has the user, and the browser the cookie of it.
            $cookies->all[$name] = bin2hex(random_bytes(16));
            $request->cookies->set($name, $cookies->all[$name]);
            $data = ['_sf2_attributes' => ['_security_' . ($config->getContext() ?? $config->getName()) => serialize($token)], '_sf2_meta' => ['u' => time(), 'c' => time(), 'l' => 0]];
            \TlaPhp\op('cache_put', "session:{$cookies->all[$name]}", ['value' => \TlaPhp\freeze($data)], null);
            return;
        }
        ($this->hidden('security.untracked_token_storage') ?? $this->hidden('security.token_storage'))->setToken($token);
    }

    /** The map of the firewalls. When only the listener of the firewall uses it, it is in there, and no service of its own. */
    private function findFirewalls(): ?object
    {
        $map = $this->hidden('security.firewall.map');
        $listener = $map === null ? $this->hidden('debug.security.firewall') ?? $this->hidden('security.firewall') : null;
        return $listener === null ? $map : \Closure::bind(fn () => $this->map, $listener, \Symfony\Component\Security\Http\Firewall::class)();
    }

    public function declareTables(): void
    {
        if (!$this->container->has('doctrine')) {
            return;
        }
        $key = 'mapped-' . \TlaPhp\symfony_fingerprint();
        $found = \TlaPhp\shelf($key);
        if ($found === null) {
            $found = ['tables' => [], 'names' => [], 'notes' => [], 'sequences' => []];
            foreach ($this->container->get('doctrine')->getManagers() as $manager) {
                $found = array_merge_recursive($found, Tables::list($manager));
            }
            \TlaPhp\shelf($key, $found);
        }
        foreach ($found['tables'] as $table) {
            \TlaPhp\op('declare', ...$table);
        }
        foreach ($found['sequences'] as $sequence) {
            \TlaPhp\op('sequence', ...$sequence);
        }
        foreach ([...$found['notes'], ...\TlaPhp\only_migrated($found['names'])] as $note) {
            \TlaPhp\note($note);
        }
    }
    public function rowOf(string $class, array $values): ?array
    {
        $manager = $this->container->has('doctrine') && class_exists($class) ? $this->container->get('doctrine')->getManagerForClass($class) : null;
        if ($manager === null) {
            return null;
        }
        $about = $manager->getClassMetadata($class);
        if ($about->discriminatorColumn !== null && $about->discriminatorValue === null) {
            \TlaPhp\invalid("Rows::add() got {$class}, of which there are no rows: give one of " . implode(', ', $about->discriminatorMap));
        }
        $platform = $manager->getConnection()->getDatabasePlatform();
        $toColumns = function (array $values) use ($about, $platform): array {
            $row = [];
            foreach ($values as $name => $value) {
                if ($about->hasField($name)) {
                    $isPlain = is_scalar($value) && !in_array($about->getTypeOfField($name), ['json', 'simple_array', 'boolean'], true);
                    $row[trim($about->getColumnName($name), '`"')] = $isPlain ? $value : \Doctrine\DBAL\Types\Type::getType($about->getTypeOfField($name))->convertToDatabaseValue($value, $platform);
                } elseif ($about->hasAssociation($name)) {
                    $row[$about->getSingleAssociationJoinColumnName($name)] = $value;
                } else {
                    $row[$name] = $value;
                }
            }
            return $row;
        };
        $defaults = [];
        $object = $about->newInstance();
        foreach ($about->getFieldNames() as $name) {
            $property = $about->getReflectionClass()->hasProperty($name) ? $about->getReflectionClass()->getProperty($name) : null;
            if ($property !== null && $property->isInitialized($object) && $property->getValue($object) !== null && !in_array($name, $about->getIdentifierFieldNames(), true)) {
                $defaults[$name] = $property->getValue($object);
            }
        }
        $defaults = $toColumns($defaults);
        // An empty text is what a class starts with before somebody gives it: Rows::add() has a better one.
        $defaults = array_filter($defaults, fn (mixed $value) => $value !== '');
        if ($about->discriminatorColumn !== null) {
            $defaults[$about->discriminatorColumn['name']] = $about->discriminatorValue;
        }
        $row = $toColumns($values);
        $table = trim($about->getTableName(), '`"');
        if (!$about->isInheritanceTypeJoined() || $about->parentClasses === []) {
            return [$table, $row, $defaults];
        }
        // Each class of the family has a table for what it adds. The first one has the number and says which class it is.
        $owners = [];
        foreach ([...$about->fieldMappings, ...$about->associationMappings] as $name => $mapping) {
            $column = $about->hasField($name) ? $about->getColumnName($name) : ($about->isAssociationWithSingleJoinColumn($name) ? $about->getSingleAssociationJoinColumnName($name) : null);
            if ($column !== null) {
                $owners[trim($column, '`"')] = $mapping['inherited'] ?? $class;
            }
        }
        $owners[$about->discriminatorColumn['name']] = $about->rootEntityName;
        $of = fn (array $columns, string $owner) => array_filter($columns, fn (string $column) => ($owners[$column] ?? $about->name) === $owner, ARRAY_FILTER_USE_KEY);
        $parents = [];
        foreach (array_reverse($about->parentClasses) as $parent) {
            $parents[] = [trim($manager->getClassMetadata($parent)->getTableName(), '`"'), $of($row, $parent), $of($defaults, $parent)];
        }
        return [$table, $of($row, $about->name), $of($defaults, $about->name), $parents];
    }

    /** See App::classOf_(). */
    public function classOf(string $table, array $values): ?string
    {
        foreach ($this->container->has('doctrine') ? $this->container->get('doctrine')->getManagers() : [] as $manager) {
            foreach ($manager->getMetadataFactory()->getAllMetadata() as $about) {
                if ($about->discriminatorColumn === null || trim($about->getTableName(), '`"') !== $table) {
                    continue;
                }
                if ($about->isInheritanceTypeJoined() && $about->parentClasses !== []) {
                    return array_intersect_key($values, array_flip($about->getIdentifierColumnNames())) === [] ? $about->name : null;
                }
                if (isset($values[$about->discriminatorColumn['name']])) {
                    return null;
                }
                return $manager->getClassMetadata($about->rootEntityName)->discriminatorValue !== null ? $about->rootEntityName : (reset($about->discriminatorMap) ?: null);
            }
        }
        return null;
    }
}

final class Laravel implements Framework
{
    private ?object $app = null;
    private bool $isConsole = false;
    private ?object $kernel = null;
    private ?object $request = null;
    private ?object $response = null;

    /** The application after its bootstrap, made once in each process: as for a request, or as artisan makes it. */
    public function app(bool $isConsole = false): object
    {
        if ($this->app !== null && $this->isConsole === $isConsole) {
            return $this->app;
        }
        $this->isConsole = $isConsole;
        $app = $this->app = require \TlaPhp\root() . '/bootstrap/app.php';
        \Closure::bind(function () use ($isConsole): void { $this->isRunningInConsole = $isConsole; }, $app, \Illuminate\Foundation\Application::class)();
        $this->givers = [];
        $app->afterBootstrapping(\Illuminate\Foundation\Bootstrap\LoadConfiguration::class, self::useModel(...));
        // Providers read the configuration, and bind their own over what is there.
        $app->afterBootstrapping(\Illuminate\Foundation\Bootstrap\LoadConfiguration::class, $this->useGiven(...));
        $app->afterBootstrapping(\Illuminate\Foundation\Bootstrap\RegisterProviders::class, $this->useGiven(...));
        $this->kernel = $app->make($isConsole ? \Illuminate\Contracts\Console\Kernel::class : \Illuminate\Contracts\Http\Kernel::class);
        $app->instance('request', \Illuminate\Http\Request::create($app->bound('config') ? $app['config']->get('app.url', 'http://localhost') : 'http://localhost'));
        $this->kernel->bootstrap();
        // A provider may have bound its own in boot().
        $this->useGiven($app);
        if (interface_exists(\Illuminate\Contracts\Events\Dispatcher::class)) {
            $app['events']->listen(\Illuminate\Mail\Events\MessageSent::class, self::noteMail(...));
        }
        return $app;
    }

    /** The database that the model has takes the place of one that it has not. */
    private static function useModel(object $app): void
    {
        $isPostgres = \TlaPhp\Php\Db::isPostgres();
        foreach ($app['config']->get('database.connections', []) as $name => $connection) {
            if (($connection['driver'] ?? '') === 'sqlite') {
                if ($name === $app['config']->get('database.default')) {
                    \TlaPhp\note('The database of the application is SQLite, which lets one process write at a time and is not modelled: it runs on ' . ($isPostgres ? 'PostgreSQL' : 'MySQL') . ' here, as #[Scenario(database: ...)] says');
                }
                $app['config']->set("database.connections.{$name}", ['driver' => $isPostgres ? 'pgsql' : 'mysql', 'host' => 'db', 'database' => 'app', 'username' => 'app', 'password' => '', 'prefix' => $connection['prefix'] ?? ''] + ($isPostgres ? ['charset' => 'utf8', 'search_path' => 'public'] : ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci']));
            }
        }
    }

    public function refuses(): ?string
    {
        foreach (array_keys(\TlaPhp\Php\App::given_()) as $wanted) {
            if ($wanted[0] === '$' || $wanted[0] === '%') {
                return "#[Bind('{$wanted}', ...)] cannot reach a request: the container of the application builds its services itself. Bind the class that has this parameter" . ($wanted[0] === '$' ? ", or a value of the configuration with #[Bind('config.services.pay.key', ...)]" : '');
            }
        }
        return null;
    }

    /** @var array<string, \Closure> what makes the services that the scenario gives */
    private array $givers = [];

    /** Puts what the scenario gives with #[Bind] into the container of the application, over what its providers say. */
    private function useGiven(object $app): void
    {
        foreach (\TlaPhp\Php\App::given_() as $wanted => $given) {
            if ($wanted[0] === '$' || $wanted[0] === '%') {
                continue;
            }
            if (str_starts_with($wanted, 'config.')) {
                $app['config']->set(substr($wanted, 7), $given);
                continue;
            }
            $wanted = ltrim($wanted, '\\');
            $isClass = is_string($given) && (class_exists($given) || interface_exists($given));
            if ($isClass && ltrim($given, '\\') === $wanted) {
                continue;
            }
            // A provider that waits until somebody needs one of its services would put its own over it later.
            if ($app->isDeferredService($wanted)) {
                $app->loadDeferredProvider($wanted);
            }
            if ($app->isAlias($wanted) || !isset($this->givers[$wanted]) || ($app->getBindings()[$wanted]['concrete'] ?? null) !== $this->givers[$wanted]) {
                $this->givers[$wanted] = $given instanceof \Closure ? $given : ($isClass ? function ($app, $parameters) use ($wanted, $given) {
                    \TlaPhp\note(ltrim($given, '\\') . " is used instead of {$wanted}, as #[Bind] says");
                    return $app->make($given, $parameters);
                } : fn () => $given);
                \Closure::bind(function () use ($wanted): void { unset($this->deferredServices[$wanted]); }, $app, \Illuminate\Foundation\Application::class)();
                $app->bind($wanted, $this->givers[$wanted], true);
            }
            foreach (array_keys($app->contextual) as $who) {
                unset($app->contextual[$who][$wanted]);
            }
        }
    }

    private static function noteMail(object $event): void
    {
        if (Mails::$isTold) {
            Mails::$isTold = false;
            return;
        }
        $message = $event->message;
        $to = implode(', ', array_map(fn ($address) => $address->getAddress(), [...$message->getTo(), ...$message->getCc(), ...$message->getBcc()]));
        \TlaPhp\op('step', "send mail to {$to}" . ($message->getSubject() === null ? '' : ": {$message->getSubject()}"));
        \TlaPhp\op('record', 'mail', $to);
    }

    public function routes(): array
    {
        $routes = [];
        foreach ($this->app()->make('router')->getRoutes()->getRoutes() as $route) {
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $routes[] = ['method' => $method, 'path' => '/' . ltrim($route->uri(), '/'), 'name' => (string) $route->getName(), 'code' => $route->getActionName()];
            }
        }
        return $routes;
    }

    public function send(string $method, string $uri, array|string|null $body, array $headers, string|int|array|object|null $user, Cookies $cookies): \TlaPhp\Php\Answer
    {
        if (is_array($user)) {
            \TlaPhp\invalid('as() takes the user, or the name that the application finds it by: what is in the session is for applications without a framework');
        }
        $app = $this->app();
        $server = [];
        $headers = array_change_key_case($headers);
        if (is_array($body)) {
            $headers += ['content-type' => 'application/json'];
            $body = json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        }
        $headers += ['accept' => 'application/json'];
        foreach ($headers as $name => $value) {
            $name = strtoupper(str_replace('-', '_', $name));
            $server[in_array($name, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $name : "HTTP_{$name}"] = $value;
        }
        $fields = [];
        if (is_string($body) && str_starts_with($headers['content-type'] ?? '', 'application/x-www-form-urlencoded')) {
            parse_str($body, $fields);
        }
        $make = fn (): object => \Illuminate\Http\Request::createFromBase(\Symfony\Component\HttpFoundation\Request::create($uri, $method, $fields, $cookies->all, [], $server, $body));
        $request = $this->prepare($make, $user, $cookies, isset($headers['x-csrf-token']) || isset($headers['x-xsrf-token']) || isset($fields['_token']));
        $this->request = $request;
        $this->response = $this->kernel->handle($request);
        foreach ($this->response->headers->getCookies() as $cookie) {
            if ($cookie->isCleared()) {
                unset($cookies->all[$cookie->getName()]);
            } else {
                $cookies->all[$cookie->getName()] = (string) $cookie->getValue();
            }
        }
        $given = [];
        foreach ($this->response->headers->all() as $name => $values) {
            $given[$name] = implode(', ', $values);
        }
        $body = $this->response->getContent();
        if ($body === false) {
            ob_start();
            $this->response->sendContent();
            $body = ob_get_clean();
        }
        return new \TlaPhp\Php\Answer($this->response->getStatusCode(), $body, $given, $this->response->exception ?? null);
    }

    /** The request as the browser of that user sends it: after a login, and with the token of the page it was on. */
    private function prepare(\Closure $make, string|int|object|null $user, Cookies $cookies, bool $hasToken): object
    {
        $request = $make();
        $router = $this->app->make('router');
        try {
            $middleware = $router->gatherRouteMiddleware($router->getRoutes()->match($request));
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
            return $request;
        }
        $middleware = array_map(fn ($one) => is_string($one) ? explode(':', $one, 2) + [1 => ''] : [$one::class, ''], $middleware);
        $has = fn (string $class): bool => array_any($middleware, fn ($one) => is_a($one[0], $class, true));
        $isSession = $has(\Illuminate\Session\Middleware\StartSession::class);
        $user = $user === null ? null : $this->find($user);
        $driver = $this->app['config']->get('session.driver');
        // These are for tests, or keep nothing on the server: a login could not be put there before the request.
        $keepsLogin = !in_array($driver, ['array', 'null', 'cookie', null], true);
        if ($isSession && $user !== null && !$keepsLogin) {
            $guard = $this->app['auth']->guard();
            ($guard instanceof \Illuminate\Auth\SessionGuard ? $guard : $this->app['auth']->guard('web'))->setUser($user);
            \TlaPhp\note("The session driver '{$driver}' keeps no login that as() could make, so the user is given to each request, and what the session would keep between requests is lost. SESSION_DRIVER=database is closer to a server.");
        } elseif ($isSession) {
            $cookie = $this->app['config']->get('session.cookie');
            $isSafe = in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true);
            if (!isset($cookies->all[$cookie]) && ($user !== null || (!$isSafe && !$hasToken))) {
                $this->openSession($cookie, $user, $cookies, $has(\Illuminate\Cookie\Middleware\EncryptCookies::class));
                $request = $make();
            }
            if (!$isSafe && !$hasToken) {
                if (isset($cookies->all['XSRF-TOKEN'])) {
                    $request->headers->set('X-XSRF-TOKEN', $cookies->all['XSRF-TOKEN']);
                } elseif ($cookies->token !== null) {
                    $request->headers->set('X-CSRF-TOKEN', $cookies->token);
                }
            }
        } elseif ($user !== null) {
            $guards = [null];
            foreach ($middleware as [$class, $names]) {
                if (is_a($class, \Illuminate\Auth\Middleware\Authenticate::class, true)) {
                    array_push($guards, ...array_filter(explode(',', $names)));
                }
            }
            foreach (array_unique($guards) as $name) {
                // Sanctum looks at the guard of the session itself, and says that there was no token.
                if ($name === null || $this->app['config']->get("auth.guards.{$name}.driver") !== 'sanctum') {
                    $this->app['auth']->guard($name)->setUser($user);
                }
            }
        }
        return $request;
    }

    /** The user as this process would read it, and not as setUp() left it. */
    private function find(string|int|object $user): object
    {
        $guard = $this->app['auth']->guard();
        $provider = method_exists($guard, 'getProvider') ? $guard->getProvider() : $this->app['auth']->createUserProvider();
        if ($provider === null) {
            return is_object($user) ? $user : \TlaPhp\invalid('The default guard of config/auth.php has no provider of users: give as() the user itself');
        }
        if (is_object($user)) {
            return $user instanceof \Illuminate\Database\Eloquent\Model && !$user->exists ? $user : $provider->retrieveById($user->getAuthIdentifier()) ?? $user;
        }
        return (is_int($user) || ctype_digit($user) ? $provider->retrieveById($user) : $provider->retrieveByCredentials(['email' => $user]))
            ?? \TlaPhp\invalid("as('{$user}') finds no user: give the number or the e-mail of one that setUp() made, or the user itself");
    }

    private function openSession(string $cookie, ?object $user, Cookies $cookies, bool $isEncrypted): void
    {
        $manager = $this->app->make('session');
        $session = $manager->driver();
        $session->start();
        if ($user !== null) {
            $guard = $this->app['auth']->guard();
            if (!$guard instanceof \Illuminate\Auth\SessionGuard) {
                $guard = $this->app['auth']->guard('web');
            }
            $session->put($guard->getName(), $user->getAuthIdentifier());
            if (method_exists($guard, 'hashPasswordForCookie') && $user->getAuthPassword()) {
                $session->put('password_hash_' . $this->app['auth']->getDefaultDriver(), $guard->hashPasswordForCookie($user->getAuthPassword()));
            }
        }
        $cookies->token = $session->token();
        $session->save();
        $id = $session->getId();
        $encrypter = $this->app->make('encrypter');
        $cookies->all[$cookie] = $isEncrypted ? $encrypter->encrypt(\Illuminate\Cookie\CookieValuePrefix::create($cookie, $encrypter->getKey()) . $id, false) : $id;
        // The request opens it again by its cookie.
        $manager->forgetDrivers();
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('session.store');
    }

    public function finish(): void { $this->kernel->terminate($this->request, $this->response); }

    public function command(string $name, array $arguments): \TlaPhp\Php\Output
    {
        $this->app(true);
        $output = new \Symfony\Component\Console\Output\BufferedOutput();
        // The Kernel shows an error and gives its number: the scenario has to see it.
        $code = $this->kernel->call($name, $arguments, $output);
        $this->kernel->terminate(new \Symfony\Component\Console\Input\ArrayInput([]), $code);
        return new \TlaPhp\Php\Output($code, $output->fetch());
    }

    public function service(string $id): object { return ($this->app ?? $this->app())->make($id); }

    /** What `artisan migrate` does: the dump of the schema, if there is one, and each migration after it. */
    /** Rows::add() asks a model itself. */
    public function rowOf(string $class, array $values): ?array { return null; }
    public function declareTables(): void
    {
        $app = $this->app(true);
        $name = $app['config']->get('database.default');
        $dump = \TlaPhp\project_file("database/schema/{$name}-schema.sql") ?? \TlaPhp\project_file("database/schema/{$name}-schema.dump");
        $done = [];
        if ($dump !== null) {
            \TlaPhp\Php\Model::schema($dump);
            $done = array_column($app['migrator']->repositoryExists() ? \TlaPhp\Php\Model::rows('migrations') : [], 'migration');
        }
        $migrator = $app->make('migrator');
        $migrator->repositoryExists() || $migrator->getRepository()->createRepository();
        $files = $migrator->getMigrationFiles([...$migrator->paths(), $app->databasePath('migrations')]);
        $failed = [];
        foreach ($files as $migration => $file) {
            if (in_array($migration, $done, true)) {
                continue;
            }
            $why = null;
            $unknown = \TlaPhp\attempt(function () use ($migrator, $migration, $file, &$why): void {
                try {
                    $made = require $file;
                    $made = is_object($made) ? $made : $migrator->resolve($migration);
                    if (!method_exists($made, 'shouldRun') || $made->shouldRun()) {
                        $made->up();
                        $migrator->getRepository()->log($migration, 1);
                    }
                } catch (\Throwable $thrown) {
                    $why = $thrown->getMessage();
                }
            });
            foreach ($app['db']->getConnections() as $connection) {
                while ($connection->transactionLevel() > 0) {
                    $connection->rollBack();
                }
            }
            if (($why = $unknown ?? $why) !== null) {
                $failed[$migration] = trim(preg_replace('/\s+/', ' ', $why));
            }
        }
        // The others still make their tables: this is no reason to know none.
        foreach (array_slice($failed, 0, 3, true) as $migration => $why) {
            \TlaPhp\note("WARNING: the migration {$migration} did not run to its end, so a table, a column or a unique key may be missing: " . substr($why, 0, 300) . '. Model::schema() in setUp() can say the tables');
        }
        if (count($failed) > 3) {
            \TlaPhp\note('WARNING: ' . (count($failed) - 3) . ' more migrations did not run to their end');
        }
        \TlaPhp\Php\App::$unmade_ = $failed === [] ? '' : '. Not every migration ran to its end: ' . substr(array_key_first($failed) . ': ' . reset($failed), 0, 400);
    }
}

/** A queue of Laravel up to where the job leaves the process. Its worker is the real one from there on. */
final class LaravelQueue extends \Illuminate\Queue\Queue implements \Illuminate\Contracts\Queue\Queue, \Illuminate\Contracts\Queue\ClearableQueue
{
    const IS_SHARED = true;

    public function __construct(private array $settings)
    {
        $this->dispatchAfterCommit = $settings['after_commit'] ?? false;
    }
    public function size($queue = null) { return count(\TlaPhp\op('waiting')); }
    public function pendingSize($queue = null) { return $this->size($queue); }
    public function delayedSize($queue = null) { return 0; }
    public function reservedSize($queue = null) { return 0; }
    public function creationTimeOfOldestPendingJob($queue = null) { return null; }
    public function push($job, $data = '', $queue = null) { return $this->give($job, $data, $queue, null); }
    public function later($delay, $job, $data = '', $queue = null) { return $this->give($job, $data, $queue, $delay); }
    public function pushRaw($payload, $queue = null, array $options = []) { return $this->put($payload, $queue, 0); }
    public function pop($queue = null, $index = 0) { return null; }
    public function clear($queue) { \TlaPhp\unsupported('Clearing a queue is not modelled'); }
    private function nameOf(mixed $queue): string { return (string) ($queue instanceof \UnitEnum ? $queue->value ?? $queue->name : $queue) ?: $this->settings['queue'] ?? 'default'; }

    private function give(mixed $job, mixed $data, mixed $queue, mixed $delay): mixed
    {
        $takes = (new \ReflectionMethod(\Illuminate\Queue\Queue::class, 'createPayload'))->getNumberOfParameters();
        $payload = $this->createPayload(...array_slice([$job, $this->nameOf($queue), $data, $delay], 0, $takes));
        return $this->enqueueUsing($job, $payload, $queue, $delay, fn (string $payload, $queue, $delay = null) => $this->put($payload, $queue, $delay === null ? 0 : $this->secondsUntil($delay)));
    }
    private function put(string $payload, mixed $queue, int $delay): mixed
    {
        $name = $this->nameOf($queue);
        if ($name !== ($this->settings['queue'] ?? 'default')) {
            \TlaPhp\note("The queue '{$name}' is not told apart from the others: the model has one queue, and its workers take every job. A worker of Laravel takes only the queues it is started with (queue:work --queue=...). When each queue has a worker of its own, their jobs run at the same time: #[Scenario(workers: 2)] tries that.");
        }
        $content = json_decode($payload, true);
        $driver = $this->settings['driver'] ?? '';
        $lease = [];
        if (in_array($driver, ['database', 'redis', 'beanstalkd'], true)) {
            $lease = ['seconds' => (int) ($this->settings['retry_after'] ?? 60), 'name' => 'retry_after', 'isOwn' => $driver === 'redis', 'timeout' => (int) ($content['timeout'] ?? 60) ?: null];
        } else {
            \TlaPhp\note("After how long the queue {$this->connectionName} gives a job that is still running to another worker is not modelled.");
        }
        $job = class_basename($content['displayName'] ?? 'job');
        $push = fn () => \TlaPhp\op('push', $job, ['runner' => self::class, 'class' => $content['data']['commandName'] ?? '', 'body' => ['payload' => $payload, 'connection' => $this->connectionName, 'queue' => $name]], $delay, $driver === 'database', $lease);
        return $driver === 'database' ? $push() : \TlaPhp\Php\Model::ask_("give the queue {$job}", $push, fn () => $driver === 'redis' ? new \RedisException('Connection lost') : new \RuntimeException('The queue did not answer'), false);
    }

    /** What `queue:work` does with one job. */
    public static function work(array $body, int $attempts, array $entry): void
    {
        $app = (new Laravel())->app(true);
        $app['events']->listen(\Illuminate\Queue\Events\JobFailed::class, function ($event) use ($app, $entry): void {
            \TlaPhp\op('job_fail', $entry);
            $app['queue.failer']->log($event->connectionName, $event->job->getQueue(), $event->job->getRawBody(), $event->exception);
        });
        $job = new LaravelJob($app, $body, ['attempts' => $attempts] + $entry);
        if ($attempts > 1 && $job->maxTries() === null && $job->retryUntil() === null) {
            $name = $job->resolveName();
            \TlaPhp\note("WARNING: a second delivery of {$name} did not run: it does not say how often it may be tried, and a worker of Laravel then takes it as failed (queue:work without --tries). With --tries=2 it runs again: give the job \$tries to see that");
        }
        $app['queue.worker']->process($body['connection'], $job, new \Illuminate\Queue\WorkerOptions());
    }
}

/** The job as the worker of Laravel sees it. */
final class LaravelJob extends \Illuminate\Queue\Jobs\Job implements \Illuminate\Contracts\Queue\Job
{
    public function __construct(object $container, private array $body, private array $entry)
    {
        [$this->container, $this->connectionName, $this->queue] = [$container, $body['connection'], $body['queue']];
    }
    public function getJobId() { return (string) $this->entry['id']; }
    public function getRawBody() { return $this->body['payload']; }
    public function attempts() { return $this->entry['attempts']; }
    public function release($delay = 0)
    {
        parent::release($delay);
        \TlaPhp\op('job_release', $this->entry, (int) $delay);
    }
}

/** The test has come to the request that the scenario is about. */
final class RequestReached extends \Error {}

/** A test of the project, which gets an application ready and asks it something. */
final class ProjectTest
{
    /** @var array{string, \Closure}|null the request that the scenario is about, and what sends it */
    private static ?array $request = null;

    public static function arrange(string $class, string $method): bool
    {
        \TlaPhp\Php\App::closeWeb_();
        $test = new $class($method);
        try {
            $test->run_($method);
        } catch (RequestReached) {
            return true;
        }
        return false;
    }

    /** A request that a test makes. The closure sends it, and gives what the application answers. */
    public static function ask(string $method, string $uri, \Closure $send): mixed
    {
        $method = strtoupper($method);
        $what = "{$method} /" . ltrim((string) (preg_replace('~^https?://[^/]+~', '', $uri)), '/');
        if (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true) && \TlaPhp\op('take_request', $what)) {
            self::$request = [$what, $send];
            throw new RequestReached();
        }
        return $send();
    }

    /** What makes ids that grow goes on from its last one, which each process of a server has of its own. */
    private const array GENERATORS = ['Symfony\Component\Uid\Ulid', 'Symfony\Component\Uid\UuidV1', 'Symfony\Component\Uid\UuidV6', 'Symfony\Component\Uid\UuidV7', 'Ramsey\Uuid\Generator\UnixTimeGenerator', 'Ulid\Ulid'];

    public static function send(): void
    {
        \TlaPhp\forget_statics(self::GENERATORS);
        [[$what, $send], self::$request] = [self::$request, null];
        $answer = $send();
        $status = $answer->getStatusCode();
        \TlaPhp\op('answer', $what, $status, $status < 400 ? null : (new \TlaPhp\Php\Answer($status, (string) $answer->getContent(), [], $answer->exception ?? null))->summary_());
    }

    /** The application as each process has it, for tests that ask for one of their own. */
    public static function getLaravel(): object
    {
        $app = \TlaPhp\Php\App::laravel_();
        // What Laravel asks to know whether it is tested: then no request needs the token of a page.
        $app->instance('env', 'testing');
        return $app;
    }
}

/** Another server that cannot be reached, or that did its work and whose answer got lost: `code` is what curl calls it. */
final class NoAnswer extends \RuntimeException
{
    public function __construct(bool $isDone, string $url)
    {
        $isDone ? parent::__construct("Operation timed out after 30001 milliseconds with 0 bytes received for {$url}", CURLE_OPERATION_TIMEDOUT) : parent::__construct("Failed to connect to {$url}: Connection refused", CURLE_COULDNT_CONNECT);
    }
}

/** What takes mail. */
abstract class Mails
{
    /** Whether it was told already, for those who hear of a mail after it was sent. */
    public static bool $isTold = false;
    public static function take(\Symfony\Component\Mailer\Envelope $envelope, object $message): void
    {
        $to = implode(', ', array_map(fn ($address) => $address->getAddress(), $envelope->getRecipients()));
        $subject = $message instanceof \Symfony\Component\Mime\Email ? $message->getSubject() : null;
        \TlaPhp\Php\Model::ask_("send mail to {$to}" . ($subject === null ? '' : ": {$subject}"), fn () => \TlaPhp\op('record', 'mail', $to), fn (bool $isDone) => new \Symfony\Component\Mailer\Exception\TransportException($isDone ? 'Connection to the mail server has been closed unexpectedly.' : 'Connection could not be established with the mail server'));
        self::$isTold = true;
    }
}

/** What other servers answer, for Guzzle. */
abstract class GuzzleWeb
{
    public function __construct(array $options = []) {}
    public function __invoke(\Psr\Http\Message\RequestInterface $request, array $options): \GuzzleHttp\Promise\PromiseInterface
    {
        try {
            [$status, $body, $headers] = \TlaPhp\Php\App::web_($request->getMethod(), (string) $request->getUri(), ['body' => (string) $request->getBody(), 'headers' => $request->getHeaders()]);
        } catch (NoAnswer $error) {
            return \GuzzleHttp\Promise\Create::rejectionFor(new \GuzzleHttp\Exception\ConnectException("cURL error {$error->getCode()}: {$error->getMessage()}", $request, null, ['errno' => $error->getCode(), 'error' => $error->getMessage()]));
        } catch (\Throwable $error) {
            return \GuzzleHttp\Promise\Create::rejectionFor($error);
        }
        $response = new \GuzzleHttp\Psr7\Response($status, $headers, $body);
        if (isset($options['on_stats'])) {
            $options['on_stats'](new \GuzzleHttp\TransferStats($request, $response, 0.0, null, []));
        }
        return \GuzzleHttp\Promise\Create::promiseFor($response);
    }
}

/** The transport of a queue: Messenger is real up to here. */
final class SymfonyTransport implements \Symfony\Component\Messenger\Transport\TransportInterface
{
    const IS_SHARED = true;
    /** @var array{string, object}|null the transport and the envelope that this process, a worker, was given */
    private static ?array $given = null;

    public function __construct(private string $name, private string $dsn, private object $serializer) {}

    public function send(\Symfony\Component\Messenger\Envelope $envelope): \Symfony\Component\Messenger\Envelope
    {
        $message = $envelope->getMessage();
        $delay = $envelope->last(\Symfony\Component\Messenger\Stamp\DelayStamp::class)?->getDelay() ?? 0;
        $sent = $envelope->withoutStampsOfType(\Symfony\Component\Messenger\Stamp\NonSendableStampInterface::class);
        $name = substr($message::class, (strrpos($message::class, '\\') ?: -1) + 1);
        $job = ['runner' => self::class, 'class' => $message::class, 'body' => ['envelope' => \TlaPhp\freeze($sent), 'transport' => $this->name]];
        if ($envelope->last(\Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp::class) !== null) {
            \TlaPhp\op('job_fail', ['name' => $name, 'job' => $job]);
            return $envelope;
        }
        $isInDatabase = str_starts_with($this->dsn, 'doctrine:');
        $push = fn () => \TlaPhp\op('push', $name, $job, (int) ceil($delay / 1000), $isInDatabase);
        $id = $isInDatabase ? $push() : \TlaPhp\Php\Model::ask_("give the queue {$name}", $push, fn () => new \Symfony\Component\Messenger\Exception\TransportException('The queue did not answer'), false);
        return $envelope->with(new \Symfony\Component\Messenger\Stamp\TransportMessageIdStamp($id));
    }
    public function get(int $fetchSize = 1): iterable
    {
        if (self::$given === null || self::$given[0] !== $this->name) {
            return [];
        }
        [[, $envelope], self::$given] = [self::$given, null];
        return [$envelope];
    }
    public function ack(\Symfony\Component\Messenger\Envelope $envelope): void {}
    public function reject(\Symfony\Component\Messenger\Envelope $envelope): void {}

    /** What a worker does with one message: the real messenger:consume. */
    public static function work(array $body, int $attempts, array $entry): void
    {
        self::$given = [$body['transport'], \TlaPhp\thaw($body['envelope'])->with(new \Symfony\Component\Messenger\Stamp\TransportMessageIdStamp($entry['id']))];
        \TlaPhp\watch('Symfony\Component\Messenger\Event\WorkerMessageFailedEvent', '__construct');
        (new \TlaPhp\Php\App())->command('messenger:consume', ['receivers' => [$body['transport']], '--limit' => 1]);
        $error = \TlaPhp\watched(2);
        if ($error !== null) {
            // It was sent again, or to the transport for failures: that is done. This is for the steps to tell why.
            throw $error;
        }
    }
}

/** The transport of mail: all is real but for the sending, and with it the listeners that complete a message. */
final class SymfonyMail extends \Symfony\Component\Mailer\Transport\AbstractTransport
{
    const IS_SHARED = true;
    public function __construct(private string $dsn, ?\Psr\EventDispatcher\EventDispatcherInterface $dispatcher = null) { parent::__construct($dispatcher); }
    public function __toString(): string { return explode(':', $this->dsn)[0] . '://'; }
    protected function doSend(\Symfony\Component\Mailer\SentMessage $message): void
    {
        Mails::take($message->getEnvelope(), $message->getOriginalMessage());
    }
}

/** What the client of HTTP gets from other servers. */
final class SymfonyWeb extends \Symfony\Component\HttpClient\MockHttpClient implements \Psr\Log\LoggerAwareInterface
{
    public function setLogger(\Psr\Log\LoggerInterface $logger): void {}
    public static function answer(string $method, string $url, array $options = []): object
    {
        try {
            [$status, $body, $headers] = \TlaPhp\Php\App::web_($method, $url, $options);
        } catch (NoAnswer $error) {
            return new \Symfony\Component\HttpClient\Response\MockResponse('', ['error' => $error->getMessage()]);
        }
        return new \Symfony\Component\HttpClient\Response\MockResponse($body, ['http_code' => $status, 'response_headers' => $headers]);
    }
}

/** The tables of an application with Doctrine, as doctrine:schema:create would make them. */
final class Tables
{
    public static function list(object $manager): array
    {
        $tables = $names = $notes = [];
        $classes = $manager->getMetadataFactory()->getAllMetadata();
        $schema = (new \Doctrine\ORM\Tools\SchemaTool($manager))->getSchemaFromMetadata($classes);
        $platform = $manager->getConnection()->getDatabasePlatform();
        foreach ($schema->getTables() as $table) {
            $columns = $unique = $foreign = [];
            $name = self::plain($table->getName());
            foreach ($table->getColumns() as $column) {
                $columns[$column->getName()] = self::describe($column, $platform);
            }
            $id = null;
            foreach ($table->getIndexes() as $index) {
                $names[] = strtolower(trim($index->getName(), '`"'));
                $isPart = ($index->hasOption('where') && $platform->supportsPartialIndexes()) || array_filter($index->hasOption('lengths') ? $index->getOption('lengths') : []) !== [];
                if ($index->isUnique() && !$index->isPrimary() && $isPart) {
                    $notes[] = "The unique index {$index->getName()} of {$name} is of a part of the rows or of the text, which is not modelled: rows that it refuses are accepted";
                } elseif ($index->isPrimary() && count($index->getUnquotedColumns()) === 1) {
                    $id = $index->getUnquotedColumns()[0];
                } elseif ($index->isPrimary() || $index->isUnique()) {
                    $unique[] = array_values($index->getUnquotedColumns());
                }
            }
            foreach ($table->getForeignKeys() as $key) {
                if (count($key->getUnquotedLocalColumns()) === 1) {
                    $delete = $key->onDelete();
                    $foreign[] = ['column' => array_values($key->getUnquotedLocalColumns())[0], 'table' => self::plain($key->getForeignTableName()), 'on' => array_values($key->getUnquotedForeignColumns())[0], 'delete' => $delete === null ? null : strtolower($delete)];
                } else {
                    $notes[] = "A foreign key of {$name} with more than one column is not modelled";
                }
            }
            if (in_array($name, array_column($tables, 0), true)) {
                \TlaPhp\unsupported("Two tables with the name {$name}, in different schemas, are not modelled");
            }
            $tables[] = [$name, $columns, $id, $unique, $foreign];
        }
        $sequences = [];
        foreach ($classes as $class) {
            if ($class->isIdGeneratorSequence() && !$class->isMappedSuperclass && $class->rootEntityName === $class->name) {
                $about = $class->sequenceGeneratorDefinition;
                $sequences[] = [self::plain($about['sequenceName']), self::plain($class->getTableName()), (int) ($about['allocationSize'] ?? 1)];
            }
        }
        return ['tables' => $tables, 'names' => $names, 'notes' => $notes, 'sequences' => $sequences];
    }

    /** Without quotes and without its schema, as SQL that names it is read. */
    private static function plain(string $name): string
    {
        $parts = explode('.', $name);
        return trim(end($parts), '`"');
    }

    /** What the database keeps in a column, from the words that Doctrine declares it with. */
    private static function describe(object $column, object $platform): array
    {
        $written = $column->getColumnDefinition() ?? $column->getType()->getSQLDeclaration($column->toArray(), $platform);
        $sql = strtolower($written);
        $match = $allowed = [];
        if (preg_match('/^\s*enum\s*\(((?:[^\')]|\'(?:[^\']|\'\')*\')*)\)/i', $written, $match) === 1) {
            preg_match_all('/\'((?:[^\']|\'\')*)\'/', $match[1], $allowed);
            $allowed = array_map(fn ($one) => str_replace("''", "'", $one), $allowed[1]);
        }
        preg_match('/^([a-z ]+?)(?:\s*\((\d+)(?:,\s*(\d+))?\))?(?:\s+(?:unsigned|with|without|charset|character|collate|comment|not|null|default|generated|auto_increment|identity)\b.*|\s*)$/s', $sql, $match);
        $type = $match[1] ?? $sql;
        $size = $match[2] ?? null;
        $kind = match (true) {
            $type === 'tinyint' && $size === '1' => 'int',
            in_array($type, ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'serial', 'bigserial', 'smallserial', 'boolean', 'bool'], true) => 'int',
            in_array($type, ['decimal', 'numeric'], true) => 'decimal',
            in_array($type, ['float', 'double', 'double precision', 'real'], true) => 'float',
            in_array($type, ['datetime', 'timestamp'], true) => 'datetime',
            $type === 'date' => 'date',
            default => 'string',
        };
        $default = $column->getDefault();
        if (is_object($default)) {
            $default = $default->toSQL($platform);
        }
        if ($kind === 'datetime' && is_string($default) && preg_match('/^(current_timestamp|now)/i', $default) === 1) {
            $default = ['now'];
        } elseif (is_string($default) && preg_match('/^current_(date|time)\b/i', $default) === 1) {
            \TlaPhp\unsupported("The default {$default} of {$column->getName()} is not modelled");
        } elseif (is_bool($default)) {
            $default = (int) $default;
        }
        return ['type' => $kind, 'nullable' => !$column->getNotnull(), 'default' => $default, 'unsigned' => str_contains($sql, 'unsigned'), 'scale' => $kind === 'decimal' ? (int) ($match[3] ?? 0) : 0]
            + ($allowed === [] ? [] : ['allowed' => $allowed])
            + \TlaPhp\column_size($type === 'tinyint' && $size === '1' ? 'tinyint' : $type, $size);
    }
}
}
