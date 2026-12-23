<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** What a program on the command line is started with: its arguments, or a request of the web as php-cgi reads it. Makes $_GET and the others of it. */
final class Request
{
    /** @var array<string, true> the paths of files that came with the request, as the program sees them */
    public array $uploads = [];
    private bool $isBodyLost = false;
    /** The body with parts, while they are read. */
    private string $rest = '';
    /** @var array<string, int>|null limits that request_parse_body() was given, while it runs: then an error is thrown */
    private ?array $limits = null;
    private ?Thrown $error = null;
    /** Whether the body was read, by PHP itself or as php://input: request_parse_body() finds nothing then. */
    public bool $isRead = false;
    /** @var array<string, string|false> the encoding that each part of the request had, when it was changed */
    public array $encodings = [];
    /** @var array<string, array<int|string, mixed>> global variables that the program did not ask for yet */
    public array $late = [];
    /** @var list<int> which of the three standard streams are a terminal */
    public array $terminals = [];
    /** @var list<string>|null what getopt() looks at, whatever the program does to $_SERVER */
    public ?array $words = null;

    /**
     * @param list<string> $arguments those after the name of the program
     * @param array<string, string> $environment with the variables of CGI, such as QUERY_STRING, for a request
     */
    public function __construct(public readonly array $arguments = [], public readonly array $environment = [], public readonly string $body = '')
    {
    }

    public function isOfWeb(): bool
    {
        return isset($this->environment['REQUEST_METHOD']);
    }

    /** @return array<string, mixed> the global variables that the program begins with */
    public function open(Interpreter $interpreter, string $file): array
    {
        $order = strtoupper($interpreter->settings()->get('variables_order'));
        $get = str_contains($order, 'G') ? $this->build($this->split($this->environment['QUERY_STRING'] ?? '', $interpreter->settings()->get('arg_separator.input')), $interpreter, 'G') : [];
        $this->isRead = $this->isOfWeb() && !$this->isBodyLost && $this->environment['REQUEST_METHOD'] === 'POST' && $interpreter->settings()->isOn('enable_post_data_reading');
        [$post, $files] = $this->isRead ? $this->readBody($interpreter, $this->body) : [[], []];
        $post = str_contains($order, 'P') ? $post : [];
        $cookies = str_contains($order, 'C') ? $this->readCookies($interpreter) : [];
        [$path, $time] = [$file, microtime(true)];
        $server = ['PHP_SELF' => $path, 'SCRIPT_NAME' => $path, 'SCRIPT_FILENAME' => $path, 'PATH_TRANSLATED' => $path, 'DOCUMENT_ROOT' => '', 'REQUEST_TIME_FLOAT' => $time, 'REQUEST_TIME' => (int) $time];
        $arguments = $this->findArguments($interpreter, $path);
        [$server, $this->words] = str_contains($order, 'S') ? [array_replace($this->environment, $server) + $arguments, $arguments['argv'] ?? null] : [[], null];
        $request = [];
        foreach (str_split($interpreter->settings()->get('request_order') ?: $order) as $letter) {
            $request = self::merge($request, ['G' => $get, 'P' => $post, 'C' => $cookies][strtoupper($letter)] ?? []);
        }
        // PHP makes these when it reads code that names them.
        $this->late = ['_SERVER' => $server, '_REQUEST' => $request, '_ENV' => str_contains($order, 'E') ? $this->environment : []];
        $sent = ['_GET' => $get, '_POST' => $post, '_COOKIE' => $cookies, '_FILES' => $files];
        $globals = PHP_VERSION_ID >= 80500 ? $arguments + $sent : $sent + $arguments;
        $code = (string) $interpreter->program->getText($file);
        foreach ($this->late as $name => $value) {
            if (str_contains($code, $name) || ($name === '_SERVER' && !$this->isOfWeb())) {
                $globals[$name] = $value;
                unset($this->late[$name]);
            }
        }
        return $globals;
    }

    /** @return array<string, mixed> $argv and $argc, which a request has only when a setting asks for them */
    private function findArguments(Interpreter $interpreter, string $path): array
    {
        if (!$this->isOfWeb()) {
            return ['argv' => [$path, ...$this->arguments], 'argc' => count($this->arguments) + 1];
        }
        if (!$interpreter->settings()->isOn('register_argc_argv')) {
            return [];
        }
        $interpreter->show(E_DEPRECATED, "Deriving \$_SERVER['argv'] from the query string is deprecated. Configure register_argc_argv=0 to turn this message off", 'Unknown', 0);
        $query = $this->environment['QUERY_STRING'] ?? '';
        $words = $query === '' ? [] : explode('+', $query);
        return ['argv' => $words, 'argc' => count($words)];
    }

    /** @return list<array{string, string}> the names and values of a query */
    private function split(string $query, string $separators): array
    {
        $pairs = [];
        for ($part = strtok($query, $separators); $part !== false; $part = strtok($separators)) {
            [$name, $value] = explode('=', $part, 2) + [1 => ''];
            $pairs[] = [urldecode($name), urldecode($value)];
        }
        return $pairs;
    }

    /**
     * The arrays that names such as `a[b][]` make. The host knows how.
     *
     * @param list<array{string, string}> $pairs
     * @param string $from what mb_http_input() calls the place that they come from, for those that have a limit
     * @return array<int|string, mixed>
     */
    private function build(array $pairs, ?Interpreter $interpreter = null, string $from = ''): array
    {
        $isTranslated = $from !== '' && $pairs !== [] && extension_loaded('mbstring') && $interpreter?->settings()->isOn('mbstring.encoding_translation') === true;
        $most = $from === '' ? PHP_INT_MAX : $this->getLimit($interpreter, 'max_input_vars');
        if (count($pairs) > $most) {
            $this->warn($interpreter, "Input variables exceeded {$most}. To increase the limit change max_input_vars in php.ini.");
            // Of a body one more is taken, and the host has the same limit.
            $last = $from === 'P' && !$isTranslated ? $this->build([$pairs[$most]]) : [];
            $pairs = $isTranslated ? [] : array_slice($pairs, 0, $most);
            // Output that begins before the body was read leaves it unread.
            $this->isBodyLost = $from === 'G' && $interpreter->settings()->isOn('display_errors') && $interpreter->settings()->isOn('display_startup_errors');
        }
        $separator = ((string) ini_get('arg_separator.input'))[0] ?? '&';
        $query = implode($separator, array_map(static fn (array $pair) => rawurlencode($pair[0]) . '=' . rawurlencode($pair[1]), $pairs));
        if ($isTranslated && $pairs !== []) {
            mb_parse_str($query, $made);
            $this->encodings[$from] = mb_http_input();
        } else {
            parse_str($query, $made);
        }
        if (array_intersect_key($made, $last ?? []) !== []) {
            throw $interpreter->unsupported('Input over the limit of max_input_vars, for a name that was there before, is not modelled');
        }
        return $made + ($last ?? []);
    }

    /** @return array<int|string, mixed> */
    private function readCookies(Interpreter $interpreter): array
    {
        $pairs = $names = [];
        foreach (explode(';', $this->environment['HTTP_COOKIE'] ?? '') as $part) {
            [$name, $value] = explode('=', ltrim($part), 2) + [1 => ''];
            // The first one of a name counts, for it is that of the longest path.
            $plain = strtr($name, ' .', '__');
            if (str_starts_with($plain, '[')) {
                $plain[0] = '_';
            }
            $bracket = strpos($plain, '[');
            if ($bracket !== false && !str_contains(substr($plain, $bracket), ']')) {
                $plain[$bracket] = '_';
            }
            if (preg_match('/^__(Host|Secure)-/', $plain, $match) === 1 && !str_starts_with($name, $match[0])) {
                continue; // a name that only looks like one that browsers protect
            }
            if ($name === '' || (isset($names[$plain]) && !str_contains($name, '['))) {
                continue;
            }
            $names[$plain] = true;
            $pairs[] = [$name, rawurldecode($value)];
        }
        return $this->build($pairs, $interpreter, 'C');
    }

    /** @return array<int|string, mixed> */
    private static function merge(array $to, array $from): array
    {
        foreach ($from as $key => $value) {
            $to[$key] = is_array($value) && is_array($to[$key] ?? null) ? self::merge($to[$key], $value) : $value;
        }
        return $to;
    }

    /** @return array{array<int|string, mixed>, array<int|string, mixed>} $_POST and $_FILES */
    private function readBody(Interpreter $interpreter, string $body): array
    {
        $type = $this->environment['CONTENT_TYPE'] ?? '';
        $most = $this->getLimit($interpreter, 'post_max_size');
        if ($most > 0 && strlen($this->body) > $most) {
            $this->warn($interpreter, 'POST Content-Length of ' . strlen($this->body) . " bytes exceeds the limit of {$most} bytes");
            return [[], []];
        }
        return match (self::cutType($type)) {
            'application/x-www-form-urlencoded' => [$this->build($this->split($this->takeBody($interpreter, $body), '&'), $interpreter, 'P'), []],
            'multipart/form-data' => $this->readParts($interpreter, $type, $body),
            default => [[], []],
        };
    }

    private function getLimit(Interpreter $interpreter, string $name): int
    {
        return $this->limits[$name] ?? (int) @ini_parse_quantity($interpreter->settings()->get($name));
    }

    /**
     * What request_parse_body() answers.
     *
     * @param array<int|string, mixed>|null $options
     * @return array{array<int|string, mixed>, array<int|string, mixed>}
     */
    public function parse(Interpreter $interpreter, ?array $options): array
    {
        $limits = [];
        foreach ($options ?? [] as $name => $value) {
            if (is_int($name)) {
                throw $interpreter->error('ValueError', 'Invalid integer key in $options argument');
            }
            $name = strtolower($key = $name);
            if (!in_array($name, ['max_file_uploads', 'max_input_vars', 'max_multipart_body_parts', 'post_max_size', 'upload_max_filesize'], true)) {
                throw $interpreter->error('ValueError', $name === '' ? 'Invalid empty string key in $options argument' : "Invalid key \"{$key}\" in \$options argument");
            }
            if (!is_int($value) && !is_string($value)) {
                throw $interpreter->error('ValueError', 'Invalid ' . (is_bool($value) ? var_export($value, true) : ($value instanceof Obj ? $interpreter->showClass($value->class) : get_debug_type($value))) . ' value in $options argument');
            }
            $limits[$name] = is_int($value) ? $value : (int) $interpreter->natives->call('ini_parse_quantity', [$value], false);
        }
        $type = $this->environment['CONTENT_TYPE'] ?? '';
        $body = $this->isRead ? '' : $this->body;
        if ($this->isRead) {
            $interpreter->natives->disk()->clearInput();
        }
        if (!$this->isOfWeb()) {
            throw $interpreter->error('RequestParseBodyException', 'Request does not provide a content type');
        }
        if (!in_array(self::cutType($type), ['application/x-www-form-urlencoded', 'multipart/form-data'], true)) {
            throw $interpreter->error('RequestParseBodyException', "Content-Type \"{$type}\" is not supported");
        }
        $this->limits = $limits;
        try {
            $made = $this->readBody($interpreter, $body);
            return $this->error === null ? $made : throw $this->error;
        } finally {
            $this->limits = $this->error = null;
        }
    }

    /** From now on the body was read, and by request_parse_body() for the last time. */
    private function takeBody(Interpreter $interpreter, string $body): string
    {
        if ($this->limits !== null) {
            $this->isRead = true;
            $interpreter->natives->disk()->clearInput();
        }
        return $body;
    }

    private static function cutType(string $type): string
    {
        return strtolower(trim((string) strtok("{$type} ", ';, ')));
    }

    private function warn(Interpreter $interpreter, string $message): void
    {
        if ($this->limits !== null && self::cutType($this->environment['CONTENT_TYPE'] ?? '') === 'multipart/form-data') {
            // PHP goes on after most of them, and throws the last.
            $error = $interpreter->error('RequestParseBodyException', $message);
            $this->error === null || $error->object->props['previous'] = $this->error->object;
            $this->error = $error;
            return;
        }
        if ($this->limits !== null) {
            $interpreter->warn("request_parse_body(): {$message}");
            return;
        }
        $interpreter->show(E_WARNING, "PHP Request Startup: {$message}", 'Unknown', 0);
    }

    /** @return array{array<int|string, mixed>, array<int|string, mixed>} */
    private function readParts(Interpreter $interpreter, string $type, string $body): array
    {
        $at = stripos($type, 'boundary');
        $at = $at === false ? false : strpos($type, '=', $at);
        if ($at === false) {
            $this->warn($interpreter, 'Missing boundary in multipart/form-data POST data');
            return [[], []];
        }
        $boundary = substr($type, $at + 1);
        if (str_starts_with($boundary, '"')) {
            $end = strpos($boundary, '"', 1);
            if ($end === false) {
                $this->warn($interpreter, 'Invalid boundary in multipart/form-data POST data');
                return [[], []];
            }
            $boundary = substr($boundary, 1, $end - 1);
        } else {
            $boundary = substr($boundary, 0, strcspn($boundary, ',;'));
        }
        if (strlen($boundary) > 5120 - 4) {
            $this->limits === null ? $this->warn($interpreter, 'Boundary too large in multipart/form-data POST data') : $interpreter->warn('Boundary too large in multipart/form-data POST data');
            return [[], []];
        }
        $this->rest = $this->takeBody($interpreter, $body);
        $mostVariables = $this->getLimit($interpreter, 'max_input_vars');
        $mostFiles = $filesLeft = $this->getLimit($interpreter, 'max_file_uploads');
        $mostParts = $this->getLimit($interpreter, 'max_multipart_body_parts');
        $mostParts = $mostParts < 0 ? $mostVariables + $mostFiles : $mostParts;
        $largest = $this->getLimit($interpreter, 'upload_max_filesize');
        $largestOfForm = $parts = $count = $unnamed = 0;
        $variables = $files = [];
        for ($at = 0; ($headers = $this->readHeaders($boundary, $at)) !== null;) {
            $shown = $headers['content-disposition'] ?? null;
            if ($shown === null) {
                continue;
            }
            if (++$parts > $mostParts) {
                $this->warn($interpreter, "Multipart body parts limit exceeded {$mostParts}. To increase the limit change max_multipart_body_parts in php.ini.");
                break;
            }
            [$name, $file] = $this->readNames($shown);
            if ($name !== null && $file === null) {
                [$value] = $this->readPart($boundary, $at);
                if (++$count <= $mostVariables) {
                    $variables[] = [$name, $value];
                } elseif ($count === $mostVariables + 1) {
                    $this->warn($interpreter, "Input variables exceeded {$mostVariables}. To increase the limit change max_input_vars in php.ini.");
                }
                $largestOfForm = strcasecmp($name, 'MAX_FILE_SIZE') === 0 ? (int) $value : $largestOfForm;
                continue;
            }
            $isSkipped = !$interpreter->settings()->isOn('file_uploads');
            if (!$isSkipped && $filesLeft <= 0) {
                $isSkipped = true;
                if ($filesLeft === 0) {
                    $filesLeft--;
                    $this->warn($interpreter, 'Maximum number of allowable file uploads has been exceeded');
                }
            }
            if ($file === null) {
                $this->warn($interpreter, 'File Upload Mime headers garbled');
                break;
            }
            $name ??= (string) $unnamed++;
            if ($isSkipped || !self::isBalanced($name)) {
                continue;
            }
            [$error, $path, $content] = [UPLOAD_ERR_NO_FILE, '', ''];
            if ($file !== '') {
                [$content, $isWhole] = $this->readPart($boundary, $at);
                $filesLeft--;
                $error = match (true) {
                    $largest > 0 && strlen($content) > $largest => UPLOAD_ERR_INI_SIZE,
                    $largestOfForm > 0 && strlen($content) > $largestOfForm => UPLOAD_ERR_FORM_SIZE,
                    !$isWhole => UPLOAD_ERR_PARTIAL,
                    default => UPLOAD_ERR_OK,
                };
            }
            if ($error === UPLOAD_ERR_OK) {
                $path = (string) $interpreter->natives->call('tempnam', [sys_get_temp_dir(), 'php'], false);
                $interpreter->natives->call('file_put_contents', [$path, $content], false);
                $this->uploads[$path] = true;
            }
            $bracket = strpos($name, '[');
            [$name, $index] = $bracket === false || !str_ends_with($name, ']') ? [$name, ''] : [substr($name, 0, $bracket), substr($name, $bracket)];
            $kind = $error === UPLOAD_ERR_OK ? (string) strstr(($headers['content-type'] ?? '') . ';', ';', true) : '';
            foreach (['name' => substr($file, max(-1, (int) strrpos("/{$file}", '/') - 1, strrpos($file, '\\') === false ? -1 : strrpos($file, '\\')) + 1), 'full_path' => $file, 'type' => $kind, 'tmp_name' => $path, 'error' => $error, 'size' => $error === UPLOAD_ERR_OK ? strlen($content) : 0] as $what => $value) {
                $files[] = ["{$name}[{$what}]{$index}", (string) $value];
            }
        }
        $files = $this->build($files);
        foreach ($files as &$file) {
            foreach (['error', 'size'] as $what) {
                if (is_array($file[$what] ?? null)) {
                    array_walk_recursive($file[$what], static function (mixed &$value): void {
                        $value = (int) $value;
                    });
                } elseif (is_array($file) && isset($file[$what])) {
                    $file[$what] = (int) $file[$what];
                }
            }
        }
        unset($file);
        return [$this->build($variables), $files];
    }

    /** Whether the brackets of a name are closed, with nothing between them. */
    private static function isBalanced(string $name): bool
    {
        $open = 0;
        foreach (str_split($name) as $at => $letter) {
            $open += $letter === '[' ? 1 : ($letter === ']' ? -1 : 0);
            if ($open < 0 || ($letter === ']' && !in_array($name[$at + 1] ?? '[', ['['], true))) {
                return false;
            }
        }
        return $open === 0;
    }

    private function readLine(int &$at): ?string
    {
        if ($at >= strlen($this->rest)) {
            return null;
        }
        $end = strpos($this->rest, "\n", $at);
        $line = $end === false ? substr($this->rest, $at) : substr($this->rest, $at, $end - $at);
        $at = $end === false ? strlen($this->rest) : $end + 1;
        return $end !== false && str_ends_with($line, "\r") ? substr($line, 0, -1) : $line;
    }

    /** @return array<string, string>|null the headers of the next part by their names in small letters */
    private function readHeaders(string $boundary, int &$at): ?array
    {
        do {
            $line = $this->readLine($at);
            if ($line === null) {
                return null;
            }
        } while ($line !== "--{$boundary}");
        $headers = [];
        $name = null;
        $text = '';
        while (($line = $this->readLine($at)) !== null && $line !== '') {
            $colon = ctype_space($line[0]) ? false : strpos($line, ':');
            if ($colon !== false) {
                if ($name !== null) {
                    $headers[$name] ??= $text;
                }
                [$name, $text] = [strtolower(substr($line, 0, $colon)), ltrim(substr($line, $colon + 1))];
            } elseif ($text !== '') {
                $text .= $line;
            }
        }
        if ($name !== null) {
            $headers[$name] ??= $text;
        }
        return $headers;
    }

    /** @return array{string, bool} the text up to the next boundary, and whether there is one */
    private function readPart(string $boundary, int &$at): array
    {
        $end = strpos($this->rest, "\n--{$boundary}", $at);
        $text = $end === false ? substr($this->rest, $at) : substr($this->rest, $at, $end - $at);
        $at = $end === false ? strlen($this->rest) : $end;
        return [$end !== false && str_ends_with($text, "\r") ? substr($text, 0, -1) : $text, $end !== false];
    }

    /** @return array{?string, ?string} the name of the field and that of the file */
    private function readNames(string $header): array
    {
        $names = ['name' => null, 'filename' => null];
        for ($rest = ltrim($header); $rest !== ''; $rest = ltrim($rest)) {
            $pair = self::cut($rest, ';');
            if (!str_contains($pair, '=')) {
                continue;
            }
            $key = strtolower(self::cut($pair, '='));
            if (array_key_exists($key, $names)) {
                $names[$key] = self::unquote($pair);
            }
        }
        return [$names['name'], $names['filename']];
    }

    /** Takes what comes before a character that is not in quotes. */
    private static function cut(string &$text, string $stop): string
    {
        for ($at = 0, $size = strlen($text); $at < $size && $text[$at] !== $stop;) {
            $quote = $text[$at++];
            if ($quote === '"' || $quote === "'") {
                while ($at < $size && $text[$at] !== $quote) {
                    $at += $text[$at] === '\\' && ($text[$at + 1] ?? '') === $quote ? 2 : 1;
                }
                $at++;
            }
        }
        $word = substr($text, 0, $at);
        $text = ltrim(substr($text, min($at, $size)), $stop);
        return $word;
    }

    private static function unquote(string $text): string
    {
        $text = ltrim($text);
        $quote = in_array($text[0] ?? '', ['"', "'"], true) ? $text[0] : '';
        $word = '';
        for ($at = $quote === '' ? 0 : 1, $size = strlen($text); $at < $size; $at++) {
            if ($quote === '' ? ctype_space($text[$at]) : $text[$at] === $quote) {
                break;
            }
            $next = $text[$at + 1] ?? '';
            if ($text[$at] === '\\' && ($next === '\\' || ($quote !== '' && $next === $quote))) {
                $at++;
            }
            $word .= $text[$at];
        }
        return $word;
    }
}
