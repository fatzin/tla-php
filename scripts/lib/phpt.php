<?php

declare(strict_types=1);

namespace TlaPhp\Scripts;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use TlaPhp\Php\PhpSourceError;
use TlaPhp\Php\Run\Disk;
use TlaPhp\Php\Run\Halt;
use TlaPhp\Php\Run\Interpreter;
use TlaPhp\Php\Run\Natives;
use TlaPhp\Php\Run\Plain;
use TlaPhp\Php\Run\Processes;
use TlaPhp\Php\Run\Program;
use TlaPhp\Php\Run\Request;
use TlaPhp\Php\Run\Settings;

/**
 * One test of php-src (.phpt): what it says, whether it can be asked of an
 * interpreter that has no network or processes, and what ours answers.
 * The code of the test is read by that interpreter and never by PHP itself.
 */
final class Phpt
{
    /** What the functions of a source file of ext/standard need, by the comments in its basic_functions.stub.php. */
    private const array NEEDS = [
        'dir.c' => 'files', 'file.c' => 'files', 'filestat.c' => 'files', 'link.c' => 'files', 'streamsfuncs.c' => 'files', 'user_filters.c' => 'files', 'main/streams/userspace.c' => 'files',
        'exec.c' => 'processes', 'proc_open.c' => 'processes', 'ftok.c' => 'processes',
        'fsock.c' => 'the network', 'dns.c' => 'the network', 'net.c' => 'the network', 'mail.c' => 'the network', 'syslog.c' => 'the network', 'head.c' => 'a web server',
        'info.c' => 'the installation of PHP', 'pageinfo.c' => 'the installation of PHP', 'win32/codepage.c' => 'Windows',
    ];
    /** The same for functions that have no such comment of their own. */
    private const array NAMES = [
        '/^(session_|output_(add|reset)_rewrite)/' => 'a web server',
        '/^(cli_|pcntl_)/' => 'processes',
        '/^(curl_|socket_|ftp_|openssl_)/' => 'the network',
        '/^(zend_|opcache_)/' => "the engine's internals",
    ];
    /** Extensions whose functions the interpreter can have. */
    private const array EXTENSIONS = ['bcmath', 'core', 'ctype', 'date', 'filter', 'hash', 'json', 'mbstring', 'pcre', 'posix', 'random', 'reflection', 'spl', 'standard', 'zlib', 'uri', ...self::PARTLY];
    /** Of these it has what applications use most. Their own tests are not measured, but those of others ask for them. */
    private const array PARTLY = ['dom', 'iconv', 'libxml', 'opcache', 'pdo', 'session', 'simplexml', 'tokenizer', 'xml', 'xmlwriter'];
    /** What starts or stops programs, loads code or sends, which the host may never do for a test, whatever the lists above say. */
    private const array STARTERS = ['dl', 'exec', 'shell_exec', 'system', 'passthru', 'popen', 'proc_open', 'proc_close', 'proc_terminate', 'proc_get_status', 'proc_nice', 'mail', 'mb_send_mail', 'fsockopen', 'pfsockopen', 'stream_socket_client', 'stream_socket_server'];
    /** The settings of run-tests.php that matter here. */
    public const array INI = ['precision' => '14', 'serialize_precision' => '-1', 'date.timezone' => 'UTC', 'error_reporting' => E_ALL . '', 'html_errors' => '0', 'zend.assertions' => '1', 'display_errors' => 'stderr', 'log_errors' => '0', 'xdebug.mode' => 'off'];

    /** What run-tests.php starts PHP with. */
    private const array OF_RUNNER = [
        'output_handler' => '', 'open_basedir' => '', 'disable_functions' => '', 'output_buffering' => 'Off', 'error_reporting' => E_ALL . '', 'display_errors' => '1', 'display_startup_errors' => '1', 'log_errors' => '0', 'html_errors' => '0',
        'report_memleaks' => '1', 'report_zend_debug' => '0', 'docref_root' => '', 'docref_ext' => '.html', 'error_prepend_string' => '', 'error_append_string' => '', 'auto_prepend_file' => '', 'auto_append_file' => '', 'ignore_repeated_errors' => '0',
        'precision' => '14', 'serialize_precision' => '-1', 'memory_limit' => '128M', 'zend.assertions' => '1', 'zend.exception_ignore_args' => '0', 'zend.exception_string_param_max_len' => '15', 'short_open_tag' => '0', 'fatal_error_backtraces' => 'Off',
    ];

    /** @var array<string, string> */
    public array $sections = [];

    /** @param (\Closure(string): list<array{string, string, int}>)|null $compiler as Lint::check(), for this process cannot start others */
    public function __construct(public readonly string $file, private readonly ?\Closure $compiler = null, private readonly ?string $home = null, private readonly ?string $source = null)
    {
        $section = '';
        $isDone = false;
        // A test may ask for limits so low that its own file could not be read with them.
        $limits = array_map(ini_get(...), $names = ['pcre.backtrack_limit', 'pcre.recursion_limit']);
        array_map(static fn (string $name) => ini_set($name, '1000000'), $names);
        foreach (preg_split('/(?<=\n)/', (string) file_get_contents($file)) ?: [] as $line) {
            if (preg_match('/^--([_A-Z]+)--/', $line, $match) === 1) {
                $section = $match[1];
                $this->sections[$section] = '';
                $isDone = false;
            } elseif (!$isDone) {
                $this->sections[$section] = ($this->sections[$section] ?? '') . $line;
                $isDone = str_starts_with($section, 'FILE') && preg_match('/^===DONE===\s*$/', $line) === 1;
            }
        }
        if (isset($this->sections['FILEEOF'])) {
            $this->sections['FILE'] = rtrim($this->sections['FILEEOF'], "\r\n");
        }
        foreach (['FILE', 'EXPECT', 'EXPECTF', 'EXPECTREGEX'] as $name) {
            if (isset($this->sections["{$name}_EXTERNAL"])) {
                $this->sections[$name] = (string) file_get_contents(dirname($file) . '/' . trim(str_replace('..', '', $this->sections["{$name}_EXTERNAL"])));
            }
        }
        array_map(ini_set(...), $names, $limits);
    }

    /**
     * What each function of PHP needs besides memory, read from the source of PHP.
     *
     * @return array<string, string>
     */
    public static function readNeeds(string $directory): array
    {
        $needs = [];
        $need = null;
        foreach (file("{$directory}/ext/standard/basic_functions.stub.php") ?: [] as $line) {
            if (preg_match('~^/\* (?:\{\{\{ )?(\S+\.[ch]) \*/~', $line, $match) === 1) {
                $need = self::NEEDS[$match[1]] ?? null;
            } elseif ($need !== null && preg_match('/^function (\w+)\(/', $line, $match) === 1) {
                $needs[strtolower($match[1])] = $need;
            }
        }
        return $needs;
    }

    /** @return list<string> settings for a PHP that runs a test: it can reach no network, and start no process, whatever the interpreter lets through */
    public static function getSafeSettings(array $needs): array
    {
        $used = [...Disk::getFunctions(), ...Processes::getQuestions(), 'fnmatch', 'sys_get_temp_dir', 'inet_pton', 'inet_ntop', 'stream_socket_recvfrom', 'escapeshellarg', 'escapeshellcmd', 'getservbyname', 'getservbyport', 'getprotobyname', 'getprotobynumber', 'phpversion', 'php_sapi_name', 'php_uname', 'header', 'header_remove', 'headers_list', 'headers_sent', 'http_response_code', 'setcookie', 'setrawcookie', 'request_parse_body', 'getrusage', 'sys_getloadavg'];
        $isHarmless = static fn (string $extension) => in_array($extension, [...array_diff(self::EXTENSIONS, ['posix'], self::PARTLY), 'tokenizer', 'iconv', 'intl', 'random', 'libxml', 'xml', 'simplexml'], true);
        $disabled = [];
        foreach (get_loaded_extensions() as $extension) {
            array_push($disabled, ...($isHarmless(strtolower($extension)) ? [] : (get_extension_funcs($extension) ?: [])));
        }
        foreach (get_extension_funcs('standard') ?: [] as $function) {
            $need = $needs[$function] ?? null;
            if (in_array($need, ['files', 'processes', 'the network', 'a web server'], true) || in_array($function, ['putenv', 'dl', 'error_log'], true)) {
                $disabled[] = $function;
            }
        }
        $disabled[] = 'ob_gzhandler';
        $settings = ['disable_functions=' . implode(',', array_unique([...array_diff($disabled, $used), ...self::STARTERS])), 'allow_url_include=0'];
        foreach (self::INI as $name => $value) {
            $settings[] = "{$name}={$value}";
        }
        return $settings;
    }

    /** @return array<string, string> the settings of its own */
    public function getSettings(): array
    {
        $settings = [];
        $text = strtr($this->sections['INI'] ?? '', ['{PWD}' => dirname($this->file), '{TMP}' => sys_get_temp_dir()]);
        $text = (string) preg_replace('/{MAIL:(\S+)}/', 'tee $1 >/dev/null', $text);
        foreach (preg_split('/\R/', trim($text)) ?: [] as $line) {
            if (str_contains($line, '=')) {
                [$name, $value] = explode('=', $line, 2);
                $settings[trim($name)] = strtr(trim($value), ['{PWD}' => dirname($this->file), '{TMP}' => sys_get_temp_dir()]);
            }
        }
        return $settings;
    }

    /**
     * Why an interpreter without files, network, processes and settings has no answer to it, or null.
     *
     * @param array<string, string> $needs
     */
    public function findObstacle(array $needs): ?string
    {
        foreach (['GZIP_POST', 'DEFLATE_POST'] as $section) {
            if (isset($this->sections[$section])) {
                return 'a web server';
            }
        }
        foreach (['PHPDBG', 'REDIRECTTEST'] as $section) {
            if (isset($this->sections[$section])) {
                return 'processes';
            }
        }
        if (isset($this->sections['XFAIL'])) {
            return 'something PHP itself fails';
        }
        if (array_diff(array_map(strtolower(...), preg_split('/\s+/', trim($this->sections['EXTENSIONS'] ?? '')) ?: []), [...self::EXTENSIONS, '']) !== []) {
            return 'other extensions';
        }
        foreach (Settings::read($this->getSettings()) as $name => $value) {
            if (is_string($value) && !Settings::isFollowed((string) $name, $value)) {
                return 'settings of php.ini';
            }
        }
        return $this->findNeed($needs);
    }

    /** Whether the test, or a file that it names, has a function of its own with this name. */
    private function declares(string $function): bool
    {
        $text = $this->sections['FILE'] ?? '';
        preg_match_all('/[\w.\/-]+\.(?:inc|php)\b/', $text, $matches);
        foreach (array_unique($matches[0]) as $name) {
            $file = dirname($this->file) . '/' . ltrim($name, '/');
            $text .= is_file($file) ? (string) file_get_contents($file) : '';
        }
        return preg_match('/\bfunction\s+&?\s*' . preg_quote($function, '/') . '\s*\(/i', $text) === 1;
    }

    /** @param array<string, string> $needs */
    private function findNeed(array $needs): ?string
    {
        try {
            $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse($this->sections['FILE'] ?? '') ?? [];
        } catch (\PhpParser\Error) {
            return null;
        }
        $natives = new \ReflectionClass(Natives::class);
        $known = $natives->newInstanceWithoutConstructor();
        $natives->getConstructor()?->invoke($known, (new \ReflectionClass(Interpreter::class))->newInstanceWithoutConstructor());
        foreach ((new NodeFinder())->find($statements, static fn (Node $node) => $node instanceof Node\Expr\FuncCall || $node instanceof Node\Expr\New_ || $node instanceof Node\Expr\ConstFetch || $node instanceof Node\Stmt\Class_ || $node instanceof Node\Expr\StaticCall || $node instanceof Node\Scalar\String_ || $node instanceof Node\Expr\ShellExec || $node instanceof Node\Stmt\Declare_ || $node instanceof Node\Stmt\HaltCompiler) as $node) {
            $name = $node instanceof Node\Expr\FuncCall || $node instanceof Node\Expr\ConstFetch ? $node->name : ($node instanceof Node\Stmt\Class_ ? $node->extends : ($node instanceof Node\Expr\New_ || $node instanceof Node\Expr\StaticCall ? $node->class : null));
            $name = $name instanceof Node\Name ? $name->getLast() : '';
            if ($node instanceof Node\Scalar\String_ || $node instanceof Node\Expr\ConstFetch) {
                continue;
            }
            if ($node instanceof Node\Stmt\Declare_ && $node->declares[0]->key->toLowerString() === 'encoding' && isset($this->getSettings()['zend.multibyte'])) {
                continue;
            }
            if ($node instanceof Node\Expr\FuncCall) {
                $name = strtolower($name);
                if ($name === '' || ($needs[$name] ?? null) === 'files' || $known->isKnown($name)) {
                    continue;
                }
                if (isset($needs[$name])) {
                    return $needs[$name];
                }
                foreach (self::NAMES as $pattern => $need) {
                    if (preg_match($pattern, $name) === 1 && !$this->declares($name)) {
                        return $need;
                    }
                }
            } elseif ($name !== '' && class_exists($name, false) && ($extension = (new \ReflectionClass($name))->getExtensionName()) !== false && !in_array(strtolower($extension), self::EXTENSIONS, true)) {
                return 'other extensions';
            } elseif ($node instanceof Node\Stmt\Declare_ && $node->declares[0]->key->toLowerString() === 'encoding') {
                return 'settings of php.ini';
            }
        }
        return null;
    }

    /** What run-tests.php starts PHP with: arguments and variables, or a request for php-cgi. */
    private function getRequest(): Request
    {
        // As run-tests.php has them, which also has a php-cgi for requests. Nothing can be started here.
        $environment = ['PATH' => '/usr/bin:/bin', 'TEST_PHP_EXECUTABLE' => PHP_BINARY, 'TEST_PHP_CGI_EXECUTABLE' => dirname(PHP_BINARY) . '/php-cgi'];
        foreach (explode("\n", trim($this->sections['ENV'] ?? '')) as $line) {
            if (str_contains($line, '=')) {
                [$name, $value] = explode('=', $line, 2);
                if ($value !== '') {
                    $environment[$name] = $value; // proc_open(), which run-tests.php uses, leaves out empty ones
                }
            }
        }
        preg_match_all('/(?:[^\s"\'\\\\]|"(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'|\\\\.)+/s', $this->sections['ARGS'] ?? '', $words);
        $arguments = array_map(static fn (string $word) => (string) preg_replace_callback('/"((?:[^"\\\\]|\\\\.)*)"|\'([^\']*)\'|\\\\(.)/s', static fn (array $part) => match (true) {
            isset($part[3]) => $part[3],
            isset($part[2]) => $part[2],
            default => (string) preg_replace('/\\\\(["$`\\\\])/', '$1', $part[1]),
        }, $word), $words[0]);
        if (array_intersect_key($this->sections, array_flip(['CGI', 'GET', 'POST', 'POST_RAW', 'PUT', 'COOKIE'])) === [] && ($this->sections['EXPECTHEADERS'] ?? '') === '') {
            return new Request($arguments, $environment);
        }
        $type = '';
        $body = [];
        foreach (explode("\n", trim($this->sections['POST_RAW'] ?? $this->sections['PUT'] ?? '')) as $line) {
            if ($type === '' && preg_match('/^Content-Type:(.*)/i', $line, $match) === 1) {
                $type = trim(str_replace("\r", '', $match[1]));
            } else {
                $body[] = $line;
            }
        }
        $isForm = isset($this->sections['POST']);
        $body = $isForm ? trim($this->sections['POST']) : implode("\n", $body);
        return new Request([], $environment + [
            'REDIRECT_STATUS' => '1', 'QUERY_STRING' => trim($this->sections['GET'] ?? ''), 'PATH_TRANSLATED' => '', 'SCRIPT_FILENAME' => '', 'HTTP_COOKIE' => trim($this->sections['COOKIE'] ?? ''),
            'REQUEST_METHOD' => isset($this->sections['PUT']) ? 'PUT' : ($isForm || isset($this->sections['POST_RAW']) ? 'POST' : 'GET'),
            'CONTENT_TYPE' => $isForm ? 'application/x-www-form-urlencoded' : $type, 'CONTENT_LENGTH' => $body === '' ? '' : (string) strlen($body),
        ], $body);
    }

    /** The one that runs, or ran last. */
    private ?Interpreter $interpreter = null;

    /**
     * Runs a program as the command line does.
     *
     * @param array<string, string> $settings
     * @param string $input what it can read from its standard input
     * @return array{?\Throwable, string} why it did not come to its end, and what it printed
     */
    private function run(string $file, string $source, array $settings = [], string $input = ''): array
    {
        $interpreter = null;
        try {
            $this->interpreter = $interpreter = new Interpreter(new Program($file, source: $source), new Plain());
            $interpreter->isCommandLine = true;
            $interpreter->compiler = $this->compiler;
            $interpreter->request = $this->getRequest();
            if (isset($this->sections['CAPTURE_STDIO'])) {
                // The others are those of the terminal that run-tests.php runs in.
                $interpreter->request->terminals = array_keys(array_diff(['STDIN', 'STDOUT', 'STDERR'], preg_split('/\s+/', strtoupper($this->sections['CAPTURE_STDIO'])) ?: []));
            }
            $interpreter->useSettings($settings + self::OF_RUNNER);
            $interpreter->standardInput = $input;
            $interpreter->diskHome = $this->home;
            $interpreter->directory = $this->source;
            $interpreter->readable = $this->source === null ? [] : [$this->source];
            $interpreter->runMain($file);
            return [null, $interpreter->output];
        } catch (\Throwable $error) {
            return [$error, $interpreter->output ?? ''];
        }
    }

    /**
     * @param array<string, string> $needs
     * @return array{string, string, string} the verdict, the reason, and what was printed
     */
    public function judge(array $needs): array
    {
        $obstacle = $this->findObstacle($needs);
        if ($obstacle !== null) {
            return ['not applicable', $obstacle, ''];
        }
        $base = substr($this->file, 0, -1 * strlen('.phpt'));
        if (trim($this->sections['SKIPIF'] ?? '') !== '') {
            [$error, $output] = $this->run("{$base}.skip.php", $this->sections['SKIPIF']);
            if ($error === null && preg_match('/^\s*(skip|xfail)/i', $output) === 1) {
                return ['not applicable', 'another system: its SKIPIF says no', ''];
            }
        }
        return $this->judgeOutput(...$this->run("{$base}.php", $this->sections['FILE'], $this->getSettings(), $this->sections['STDIN'] ?? ''));
    }

    /** @return array{string, string, string}|null what judge() would say of a program that PHP ended because it needed too much memory */
    public function judgeKilled(): ?array
    {
        try {
            return $this->interpreter?->endForMemory() === true ? $this->judgeOutput(null, $this->interpreter->output) : null;
        } catch (\Throwable $error) {
            return $this->judgeOutput($error, $this->interpreter->output);
        }
    }

    /** @return array{string, string, string} */
    private function judgeOutput(?\Throwable $error, string $output): array
    {
        if ($error === null) {
            $headers = $this->findWrongHeader();
            return $this->matches($output) && $headers === null ? ['passed', '', $output] : ['wrong', $headers ?? 'another output', $output];
        }
        $reason = $error->getMessage();
        if (!$this->agreesSoFar($output)) {
            return ['wrong', "another output, before it stopped: {$reason}", $output];
        }
        if ($error instanceof Halt) {
            $expectsWarning = preg_match('/(Warning|Notice|Deprecated)/', $this->getExpected()) === 1 || preg_match('/set_error_handler|error_reporting|error_get_last|@/', $this->sections['FILE']) === 1;
            return [$expectsWarning ? 'stopped' : 'wrong', ($expectsWarning ? '' : 'stopped where PHP says nothing: ') . $error->reason, $output];
        }
        return ['refused', $error instanceof PhpSourceError ? $reason : 'a defect of the interpreter: ' . $error::class . ": {$reason} at {$error->getFile()}:{$error->getLine()}", $output];
    }

    /** As run-tests.php compares them: only those that the test names, and the last one of a name. */
    private function findWrongHeader(): ?string
    {
        $read = static function (array $lines): array {
            $headers = [];
            foreach ($lines as $line) {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[trim($name)] = trim($value);
                }
            }
            return $headers;
        };
        $wanted = $read(preg_split('/[\n\r]+/', $this->sections['EXPECTHEADERS'] ?? '') ?: []);
        $sent = $wanted === [] ? [] : $read($this->interpreter?->headers()->getSent() ?? []);
        foreach ($wanted as $name => $value) {
            if (($sent[$name] ?? null) !== $value) {
                return "another header: {$name}: " . ($sent[$name] ?? 'none');
            }
        }
        return null;
    }

    public function getExpected(): string
    {
        return str_replace("\r\n", "\n", trim($this->sections['EXPECT'] ?? $this->sections['EXPECTF'] ?? $this->sections['EXPECTREGEX'] ?? ''));
    }

    /** As run-tests.php compares. */
    public function matches(string $output): bool
    {
        $output = str_replace("\r\n", "\n", trim($output));
        if (isset($this->sections['EXPECT'])) {
            return $output === $this->getExpected();
        }
        $pattern = isset($this->sections['EXPECTF']) ? self::toPattern($this->getExpected()) : $this->getExpected();
        return preg_match("/^{$pattern}$/s", $output) === 1;
    }

    /** Whether the lines that were printed before it stopped are those that PHP prints first, the last one as far as it goes. */
    public function agreesSoFar(string $output): bool
    {
        $lines = explode("\n", str_replace("\r\n", "\n", ltrim($output)));
        $last = (string) array_pop($lines);
        if (isset($this->sections['EXPECTREGEX'])) {
            return true;
        }
        foreach (explode("\n", $this->getExpected()) as $index => $expected) {
            if ($index === count($lines)) {
                $known = isset($this->sections['EXPECTF']) ? explode('%', $expected)[0] : $expected;
                return isset($this->sections['EXPECTF']) ? strncmp($known, $last, min(strlen($known), strlen($last))) === 0 : str_starts_with($known, $last);
            }
            if (isset($this->sections['EXPECTF']) && preg_match('/%[aAwr]/', $expected) === 1) {
                return true;
            }
            if (isset($this->sections['EXPECTF']) ? preg_match('/^' . self::toPattern($expected) . '$/s', $lines[$index]) !== 1 : $lines[$index] !== $expected) {
                return false;
            }
        }
        return trim(implode('', array_slice($lines, $index + 1)) . $last) === '';
    }

    private static function toPattern(string $expected): string
    {
        $pattern = '';
        foreach (preg_split('/%r(.*?)%r/s', $expected, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $index => $part) {
            $pattern .= $index % 2 === 1 ? "({$part})" : preg_quote($part, '/');
        }
        return strtr($pattern, ['%e' => '\/', '%s' => '[^\r\n]+', '%S' => '[^\r\n]*', '%a' => '.+?', '%A' => '.*?', '%w' => '\s*', '%i' => '[+-]?\d+', '%d' => '\d+', '%x' => '[0-9a-fA-F]+', '%f' => '[+-]?(?:\d+|(?=\.\d))(?:\.\d+)?(?:[Ee][+-]?\d+)?', '%c' => '.', '%0' => '\x00']);
    }
}
