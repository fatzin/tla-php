<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/**
 * The headers of an answer. The command line of PHP takes them and shows them nowhere, a request keeps them.
 * Both refuse more of them as soon as something was printed.
 */
final class Headers
{
    public const array FUNCTIONS = ['header' => true, 'header_remove' => true, 'headers_sent' => true, 'headers_list' => true, 'http_response_code' => true, 'setcookie' => true, 'setrawcookie' => true, 'header_register_callback' => true];
    private const string FORBIDDEN = '",", ";", " ", "\t", "\r", "\n", "\013", or "\014"';

    /** What php-cgi says for a status without a line of its own. */
    private const array REASONS = [
        100 => 'Continue', 101 => 'Switching Protocols', 200 => 'OK', 201 => 'Created', 202 => 'Accepted', 203 => 'Non-Authoritative Information', 204 => 'No Content', 205 => 'Reset Content', 206 => 'Partial Content',
        300 => 'Multiple Choices', 301 => 'Moved Permanently', 302 => 'Found', 303 => 'See Other', 304 => 'Not Modified', 305 => 'Use Proxy', 307 => 'Temporary Redirect', 308 => 'Permanent Redirect',
        400 => 'Bad Request', 401 => 'Unauthorized', 402 => 'Payment Required', 403 => 'Forbidden', 404 => 'Not Found', 405 => 'Method Not Allowed', 406 => 'Not Acceptable', 407 => 'Proxy Authentication Required',
        408 => 'Request Timeout', 409 => 'Conflict', 410 => 'Gone', 411 => 'Length Required', 412 => 'Precondition Failed', 413 => 'Request Entity Too Large', 414 => 'Request-URI Too Long', 415 => 'Unsupported Media Type',
        416 => 'Requested Range Not Satisfiable', 417 => 'Expectation Failed', 426 => 'Upgrade Required', 428 => 'Precondition Required', 429 => 'Too Many Requests', 431 => 'Request Header Fields Too Large',
        451 => 'Unavailable For Legal Reasons', 500 => 'Internal Server Error', 501 => 'Not Implemented', 502 => 'Bad Gateway', 503 => 'Service Unavailable', 504 => 'Gateway Timeout', 505 => 'HTTP Version Not Supported',
        506 => 'Variant Also Negotiates', 511 => 'Network Authentication Required',
    ];

    /** @var list<string> those of a request */
    private array $lines = [];
    private bool $hasType = false;
    private string $line = '';
    private bool $isSent = false;
    /** @var array{string, int} where the program printed first */
    private array $start = ['', 0];
    private int $status = 0;
    private bool $hasLine = false;
    private mixed $callback = null;

    public function __construct(private readonly Interpreter $interpreter)
    {
        if ($interpreter->isRequest) {
            $this->status = 200;
            $this->lines = $interpreter->settings()->isOn('expose_php') ? ['X-Powered-By: PHP/' . PHP_VERSION] : [];
        }
    }

    /** @return list<string> what a request answers before its text */
    public function getSent(): array
    {
        $status = $this->line !== '' ? ltrim((string) strstr($this->line, ' ')) : $this->status . (isset(self::REASONS[$this->status]) ? ' ' . self::REASONS[$this->status] : '');
        return [...($this->status === 200 ? [] : ["Status: {$status}"]), ...$this->lines];
    }

    /** Sends the headers when something has left the program. */
    public function look(): void
    {
        $interpreter = $this->interpreter;
        if (!$this->isSent && ($interpreter->buffers === [] ? $interpreter->output : $interpreter->buffers[0][0]) !== '') {
            $this->start = [Interpreter::showFile($interpreter->current->function->file ?? ''), $interpreter->current->line ?? 0];
            $this->send();
        }
    }

    public function send(): void
    {
        if ($this->isSent) {
            return;
        }
        $this->isSent = true;
        $this->interpreter->isSilent = false;
        $settings = $this->interpreter->settings();
        if (!$this->hasType && $this->interpreter->isRequest && $settings->get('default_mimetype') !== '') {
            $this->hasType = true;
            $this->lines[] = 'Content-type: ' . $settings->get('default_mimetype') . ($settings->get('default_charset') !== '' && strncasecmp($settings->get('default_mimetype'), 'text/', 5) === 0 ? '; charset=' . $settings->get('default_charset') : '');
        }
        if ($this->callback === null) {
            return;
        }
        // What the callback prints comes before what made the headers leave.
        $interpreter = $this->interpreter;
        if ($interpreter->buffers === []) {
            [$text, $interpreter->output] = [$interpreter->output, ''];
        } else {
            [$text, $interpreter->buffers[0][0]] = [$interpreter->buffers[0][0], ''];
        }
        try {
            $interpreter->callValue($this->callback, []);
        } finally {
            if ($interpreter->buffers === []) {
                $interpreter->output .= $text;
            } else {
                $interpreter->buffers[0][0] .= $text;
            }
        }
    }

    /** @param array<int, mixed> $args */
    public function call(string $name, array &$args): mixed
    {
        $interpreter = $this->interpreter;
        $this->look();
        switch ($name) {
            case 'headers_list':
                // The command line keeps none.
                return $this->lines;
            case 'headers_sent':
                foreach ([0, 1] as $index) {
                    if (array_key_exists($index, $args)) {
                        $args[$index] = $this->start[$index];
                    }
                }
                return $this->isSent;
            case 'header_register_callback':
                $this->callback = $args[0];
                return true;
            case 'header_remove':
                $this->remove($args[0] ?? null);
                return null;
            case 'header':
                $this->add($args[0], $args[2] ?? 0, $args[1] ?? true);
                return null;
            case 'http_response_code':
                return $this->setStatus($args[0] ?? 0);
            default:
                return $this->setCookie($name, $args);
        }
    }

    private function isLate(string $what): bool
    {
        if ($this->isSent) {
            $this->interpreter->warn($what . ' - headers already sent' . ($this->start[0] === '' ? '' : ($what[0] === 'h' ? '' : ' by') . " (output started at {$this->start[0]}:{$this->start[1]})"));
        }
        return $this->isSent;
    }

    private function setStatus(int $status): int|bool
    {
        if ($status === 0) {
            return $this->status ?: false;
        }
        if ($this->isLate('http_response_code(): Cannot set response code')) {
            return false;
        }
        if ($this->hasLine && PHP_VERSION_ID >= 80500) {
            $this->interpreter->warn("http_response_code(): Calling http_response_code() after header('HTTP/...') has no effect");
        }
        [$before, $this->status] = [$this->status, $status];
        return $before ?: true;
    }

    private function remove(?string $name): void
    {
        if (!$this->isLate('Cannot modify header information') && str_contains(rtrim($name ?? '', " \t\n\r\v\f"), ':')) {
            $this->interpreter->warn('Header to delete may not contain colon.');
        } elseif (!$this->isSent) {
            $this->lines = $name === null ? [] : $this->without(rtrim($name, " \t\n\r\v\f"));
        }
    }

    /** @return list<string> the lines that have another name */
    private function without(string $name): array
    {
        return array_values(array_filter($this->lines, static fn (string $line) => strncasecmp($line, "{$name}:", strlen($name) + 1) !== 0));
    }

    private function add(string $line, int $status, bool $replaces = false): bool
    {
        if ($this->isLate('Cannot modify header information')) {
            return false;
        }
        if ($line === '') {
            return false;
        }
        $line = rtrim($line, " \t\n\r\v\f");
        $strange = $line[strcspn($line, "\r\n\0")] ?? null;
        if ($strange !== null) {
            $this->interpreter->warn($strange === "\0" ? 'Header may not contain NUL bytes' : 'Header may not contain more than a single header, new line detected');
            return false;
        }
        if (strncasecmp($line, 'HTTP/', 5) === 0) {
            $this->status = preg_match('/ +([0-9]*)/', $line, $match) === 1 ? (int) $match[1] : 200;
            $this->hasLine = true;
            $this->line = $line;
            return true;
        }
        $name = strtolower(strstr($line, ':', true) ?: '');
        if ($name === 'content-type' && !headers_sent()) {
            header($line); // mb_output_handler() of the host looks at it
        }
        if ($name === 'location' && ($this->status < 300 || $this->status > 399) && $this->status !== 201) {
            $this->change(302);
        } elseif ($name === 'www-authenticate') {
            $this->change(401);
        }
        if ($status !== 0) {
            $this->change($status);
        }
        if ($this->interpreter->isRequest) {
            if ($name === 'content-type') {
                $this->hasType = true;
                $type = ltrim(substr($line, strlen('content-type:')));
                $charset = $this->interpreter->settings()->get('default_charset');
                if ($charset !== '' && strncmp($type, 'text/', 5) === 0 && !str_contains($type, 'charset=')) {
                    $line = "Content-type: {$type};charset={$charset}";
                }
            }
            $this->lines = [...($replaces && $name !== '' ? $this->without($name) : $this->lines), $line];
        }
        return true;
    }

    private function change(int $status): void
    {
        if ($status !== $this->status) {
            [$this->status, $this->hasLine, $this->line] = [$status, false, ''];
        }
    }

    /** @param array<int, mixed> $args */
    private function setCookie(string $name, array $args): bool
    {
        $options = ['expires' => 0, 'path' => (string) ($args[3] ?? ''), 'domain' => (string) ($args[4] ?? ''), 'secure' => $args[5] ?? false, 'httponly' => $args[6] ?? false, 'samesite' => '', 'partitioned' => false];
        if (is_array($args[2] ?? 0)) {
            if (count($args) > 3) {
                throw $this->interpreter->error('ArgumentCountError', "{$name}(): Expects exactly 3 arguments when argument #3 (\$expires_or_options) is an array");
            }
            $known = PHP_VERSION_ID >= 80500 ? $options : array_diff_key($options, ['partitioned' => 0]);
            foreach ($args[2] as $key => $value) {
                if (is_int($key)) {
                    throw $this->interpreter->error('ValueError', "{$name}(): option array cannot have numeric keys");
                }
                $option = strtolower($key);
                $options[$option] = match (isset($known[$option]) ? $option : '') {
                    'expires' => $this->interpreter->castTo('int', $value),
                    'path', 'domain', 'samesite' => $this->interpreter->toString($value),
                    'secure', 'httponly', 'partitioned' => $this->interpreter->castTo('bool', $value),
                    default => throw $this->interpreter->error('ValueError', "{$name}(): option \"{$key}\" is invalid"),
                };
            }
        } else {
            $options['expires'] = $args[2] ?? 0;
        }
        $isStrange = static fn (string $text, string $more = '') => strpbrk($text, ",; \t\r\n\v\f{$more}") !== false;
        $fault = match (true) {
            $args[0] === '' => 'Argument #1 ($name) ' . (PHP_VERSION_ID >= 80400 ? 'must not' : 'cannot') . ' be empty',
            $isStrange($args[0], '=') => 'Argument #1 ($name) cannot contain "=", ' . self::FORBIDDEN,
            $name === 'setrawcookie' && $isStrange($args[1] ?? '') => 'Argument #2 ($value) cannot contain ' . self::FORBIDDEN,
            $isStrange($options['path']) => '"path" option cannot contain ' . self::FORBIDDEN,
            $isStrange($options['domain']) => '"domain" option cannot contain ' . self::FORBIDDEN,
            $options['expires'] >= 253_402_300_800 => '"expires" option cannot have a year greater than 9999',
            $options['partitioned'] && !$options['secure'] => '"partitioned" option cannot be used without "secure" option',
            default => null,
        };
        if ($fault !== null) {
            throw $this->interpreter->error('ValueError', "{$name}(): {$fault}");
        }
        $value = $args[1] ?? '';
        $line = "Set-Cookie: {$args[0]}=" . match (true) {
            $value === '' => 'deleted; expires=Thu, 01 Jan 1970 00:00:01 GMT; Max-Age=0',
            default => ($name === 'setcookie' ? rawurlencode($value) : $value) . ($options['expires'] > 0 ? '; expires=' . gmdate('D, d M Y H:i:s', $options['expires']) . ' GMT; Max-Age=' . max(0, $options['expires'] - time()) : ''),
        };
        foreach (['path' => 'path', 'domain' => 'domain', 'secure' => 'secure', 'httponly' => 'HttpOnly', 'samesite' => 'SameSite', 'partitioned' => 'Partitioned'] as $option => $shown) {
            $line .= is_string($options[$option]) ? ($options[$option] === '' ? '' : "; {$shown}={$options[$option]}") : ($options[$option] ? "; {$shown}" : '');
        }
        return $this->add($line, 0);
    }
}
