<?php

declare(strict_types=1);

// PSR interfaces, as the interpreter of `tla php` runs them. See THIRD-PARTY.md for their licenses. This file is read, never executed.

namespace Psr\Log {
interface LoggerInterface { const MODELLED_BY = NullLogger::class; }
class LogLevel { const EMERGENCY = 'emergency'; const ALERT = 'alert'; const CRITICAL = 'critical'; const ERROR = 'error'; const WARNING = 'warning'; const NOTICE = 'notice'; const INFO = 'info'; const DEBUG = 'debug'; }
/** Logs change nothing another process can see. */
class NullLogger implements LoggerInterface
{
    public function emergency($message, array $context = []): void {}
    public function alert($message, array $context = []): void {}
    public function critical($message, array $context = []): void {}
    public function error($message, array $context = []): void {}
    public function warning($message, array $context = []): void {}
    public function notice($message, array $context = []): void {}
    public function info($message, array $context = []): void {}
    public function debug($message, array $context = []): void {}
    public function log($level, $message, array $context = []): void {}
}
trait LoggerAwareTrait { protected ?LoggerInterface $logger = null; public function setLogger(LoggerInterface $logger): void { $this->logger = $logger; } }
interface LoggerAwareInterface {}
}

namespace Psr\Clock {
interface ClockInterface { const MODELLED_BY = ModelledClock::class; public function now(): \DateTimeImmutable; }
class ModelledClock implements ClockInterface { public function now(): \DateTimeImmutable { return new \DateTimeImmutable('now'); } }
}

namespace Psr\Container {
interface ContainerInterface { const MODELLED_BY = ModelledContainer::class; public function get(string $id); public function has(string $id): bool; }
interface ContainerExceptionInterface extends \Throwable {}
interface NotFoundExceptionInterface extends ContainerExceptionInterface {}
class ModelledContainer implements ContainerInterface
{
    public function get(string $id) { return \TlaPhp\Php\Container::get()->make($id); }
    public function has(string $id): bool { return \TlaPhp\Php\Container::get()->has($id); }
}
}

namespace Psr\SimpleCache {
interface CacheInterface { const MODELLED_BY = ModelledSimpleCache::class; }
/** A cache of PSR-16 as yiisoft/cache-file has it: a null that was set is kept, and is what get() gives, not the default. */
class ModelledSimpleCache implements CacheInterface
{
    const IS_SHARED = true;
    /** The world cannot keep a null, so it keeps this. */
    private const A_NULL = ['#null' => true];
    private static function seconds($ttl): ?int { return $ttl instanceof \DateInterval ? (new \DateTimeImmutable('now'))->add($ttl)->getTimestamp() - time() : $ttl; }
    public function get(string $key, mixed $default = null): mixed { $kept = \TlaPhp\op('cache_get', $key); return $kept === null ? $default : ($kept === self::A_NULL ? null : \TlaPhp\thaw($kept)); }
    public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool { $seconds = self::seconds($ttl); return $seconds !== null && $seconds <= 0 ? $this->delete($key) : \TlaPhp\op('cache_put', $key, $value === null ? self::A_NULL : \TlaPhp\freeze($value), $seconds); }
    public function delete(string $key): bool { \TlaPhp\op('cache_forget', $key); return true; }
    public function has(string $key): bool { return \TlaPhp\op('cache_get', $key) !== null; }
    public function clear(): bool { return \TlaPhp\op('cache_flush', ''); }
    public function getMultiple(iterable $keys, mixed $default = null): iterable { $values = []; foreach ($keys as $key) { $values[$key] = $this->get($key, $default); } return $values; }
    public function setMultiple(iterable $values, null|int|\DateInterval $ttl = null): bool { foreach ($values as $key => $value) { $this->set((string) $key, $value, $ttl); } return true; }
    public function deleteMultiple(iterable $keys): bool { foreach ($keys as $key) { $this->delete($key); } return true; }
}
}

namespace Psr\EventDispatcher {
interface EventDispatcherInterface { public function dispatch(object $event); }
interface StoppableEventInterface { public function isPropagationStopped(): bool; }
}

namespace Psr\Http\Message {
interface MessageInterface {}
interface RequestInterface extends MessageInterface {}
interface ServerRequestInterface extends RequestInterface { const MODELLED_BY = ModelledRequest::class; }
interface ResponseInterface extends MessageInterface { const MODELLED_BY = ModelledResponse::class; }
interface StreamInterface {}
interface UriInterface {}
interface RequestFactoryInterface { const MODELLED_BY = ModelledRequestFactory::class; }
interface ServerRequestFactoryInterface { const MODELLED_BY = ModelledServerRequestFactory::class; }
interface ResponseFactoryInterface { const MODELLED_BY = ModelledResponseFactory::class; }
interface StreamFactoryInterface { const MODELLED_BY = ModelledStreamFactory::class; }
interface UriFactoryInterface { const MODELLED_BY = ModelledUriFactory::class; }

/** What a stream keeps: its text, where the next read or write is, whether a read has gone to the end. The copies of a stream share it, as they share the resource. */
class ModelledBuffer { public string $data = ''; public int $position = 0; public bool $isAtEnd = false; public bool $isOpen = true; }
/** The body of a message as slim/psr7 has it: a Stream over php://temp. Writing and reading go on from where the last one stopped. */
class ModelledStream implements StreamInterface, \Stringable
{
    private ModelledBuffer $buffer;
    public function __construct(string $text = '') { $this->buffer = new ModelledBuffer(); $this->buffer->data = $text; }
    public function __toString(): string
    {
        if (!$this->buffer->isOpen) {
            return '';
        }
        $this->rewind();
        return $this->getContents();
    }
    public function close(): void { $this->buffer->isOpen = false; }
    public function detach() { \TlaPhp\unsupported('detach() hands out a PHP resource: not modelled'); }
    public function getMetadata($key = null) { \TlaPhp\unsupported('getMetadata() describes a PHP resource: not modelled'); }
    public function getSize(): ?int { return $this->buffer->isOpen ? strlen($this->buffer->data) : null; }
    public function tell(): int { return $this->buffer->isOpen ? $this->buffer->position : throw new \RuntimeException('Could not get the position of the pointer in stream.'); }
    public function eof(): bool { return !$this->buffer->isOpen || $this->buffer->isAtEnd; }
    public function isReadable(): bool { return $this->buffer->isOpen; }
    public function isWritable(): bool { return $this->buffer->isOpen; }
    public function isSeekable(): bool { return $this->buffer->isOpen; }
    /** Past the end is allowed; before the start is not. */
    public function seek($offset, $whence = SEEK_SET): void
    {
        $target = !$this->buffer->isOpen ? -1 : match ($whence) { SEEK_SET => $offset, SEEK_CUR => $this->buffer->position + $offset, SEEK_END => strlen($this->buffer->data) + $offset, default => -1 };
        if ($target < 0) {
            throw new \RuntimeException('Could not seek in stream.');
        }
        [$this->buffer->position, $this->buffer->isAtEnd] = [$target, false];
    }
    public function rewind(): void
    {
        if (!$this->buffer->isOpen) {
            throw new \RuntimeException('Could not rewind stream.');
        }
        [$this->buffer->position, $this->buffer->isAtEnd] = [0, false];
    }
    /** Asking for more than is left, or reading at the end, is what makes eof() true. */
    public function read($length): string
    {
        if (!$this->buffer->isOpen || $length <= 0) {
            throw new \RuntimeException('Could not read from stream.');
        }
        $left = max(0, strlen($this->buffer->data) - $this->buffer->position);
        $text = $left === 0 ? '' : substr($this->buffer->data, $this->buffer->position, $length);
        $this->buffer->position += strlen($text);
        $this->buffer->isAtEnd = $this->buffer->isAtEnd || $length > $left;
        return $text;
    }
    public function write($string): int
    {
        if (!$this->buffer->isOpen) {
            throw new \RuntimeException('Could not write to stream.');
        }
        $data = str_pad($this->buffer->data, $this->buffer->position, "\0");
        $this->buffer->data = substr($data, 0, $this->buffer->position) . $string . substr($data, $this->buffer->position + strlen($string));
        $this->buffer->position += strlen($string);
        return strlen($string);
    }
    /** What is left, which is nothing after a write. */
    public function getContents(): string
    {
        if (!$this->buffer->isOpen) {
            throw new \RuntimeException('Could not get contents of stream.');
        }
        $text = substr($this->buffer->data, min($this->buffer->position, strlen($this->buffer->data)));
        $this->buffer->position = max($this->buffer->position, strlen($this->buffer->data));
        $this->buffer->isAtEnd = true;
        return $text;
    }
}

/** The headers of slim/psr7: a name keeps the spelling it had first, whatever the case later; the values are a list of trimmed strings. */
class ModelledHeaders
{
    /** @var array<string, array{string, list<string>}> the lower case name => the name as written, the values */
    protected array $headers = [];
    public function __construct(array $headers = [], ?array $globals = null) { foreach ($headers as $name => $value) { $this->addHeader($name, $value); } }
    public function addHeader($name, $value): static
    {
        [$values, $original, $normalized] = $this->prepare_($name, $value);
        $this->headers[$normalized] = isset($this->headers[$normalized]) ? [$this->headers[$normalized][0], [...$this->headers[$normalized][1], ...$values]] : [$original, $values];
        return $this;
    }
    public function setHeader($name, $value): static
    {
        [$values, $original, $normalized] = $this->prepare_($name, $value);
        $this->headers[$normalized] = [isset($this->headers[$normalized]) ? $this->headers[$normalized][0] : $original, $values];
        return $this;
    }
    public function removeHeader(string $name): static { unset($this->headers[strtolower($name)]); return $this; }
    public function hasHeader(string $name): bool { return isset($this->headers[strtolower($name)]); }
    public function getHeader(string $name, $default = []): array
    {
        if (isset($this->headers[strtolower($name)])) {
            return $this->headers[strtolower($name)][1];
        }
        if (empty($default)) {
            return $default;
        }
        $this->validate_($name, $default);
        return $this->trim_($default);
    }
    public function getHeaders(bool $originalCase = false): array
    {
        $all = [];
        foreach ($this->headers as $normalized => [$original, $values]) {
            $all[$originalCase ? $original : $normalized] = $values;
        }
        return $all;
    }
    private function prepare_($name, $value): array
    {
        $this->validate_($name, $value);
        return [$this->trim_($value), $name, strtolower($name)];
    }
    private function validate_($name, $value): void
    {
        if (!is_string($name) || preg_match("@^[!#$%&'*+.^_`|~0-9A-Za-z-]+$@D", $name) !== 1) {
            throw new \InvalidArgumentException('Header name must be an RFC 7230 compatible string.');
        }
        $items = is_array($value) ? $value : [$value];
        if (empty($items)) {
            throw new \InvalidArgumentException('Header values must be a string or an array of strings, empty array given.');
        }
        foreach ($items as $item) {
            if ((!is_numeric($item) && !is_string($item)) || preg_match("@^[ \t\x21-\x7E\x80-\xFF]*$@D", (string) $item) !== 1) {
                throw new \InvalidArgumentException('Header values must be RFC 7230 compatible strings.');
            }
        }
    }
    private function trim_($value): array { return array_map(fn ($item) => trim((string) $item, " \t"), is_array($value) ? $value : [$value]); }
}

/** What requests and responses have in common in slim/psr7. The body is shared by the copies of a message, as the stream it keeps is. */
trait ModelledMessage
{
    protected string $protocolVersion = '1.1';
    protected $headers;
    protected $body;
    public function __clone() { $this->headers = clone $this->headers; }
    public function getProtocolVersion(): string { return $this->protocolVersion; }
    public function withProtocolVersion($version): static
    {
        if (!in_array($version, ['1.0', '1.1', '2.0', '2'], true)) {
            throw new \InvalidArgumentException('Invalid HTTP version. Must be one of: 1.0, 1.1, 2.0, 2');
        }
        $copy = clone $this;
        $copy->protocolVersion = $version;
        return $copy;
    }
    public function getHeaders(): array { return $this->headers->getHeaders(true); }
    public function hasHeader($name): bool { return $this->headers->hasHeader($name); }
    public function getHeader($name): array { return $this->headers->getHeader($name); }
    public function getHeaderLine($name): string { return implode(',', $this->headers->getHeader($name)); }
    public function withHeader($name, $value): static { $copy = clone $this; $copy->headers->setHeader($name, $value); return $copy; }
    public function withAddedHeader($name, $value): static { $copy = clone $this; $copy->headers->addHeader($name, $value); return $copy; }
    public function withoutHeader($name): static { $copy = clone $this; $copy->headers->removeHeader($name); return $copy; }
    public function getBody(): StreamInterface { return $this->body; }
    public function withBody(StreamInterface $body): static { $copy = clone $this; $copy->body = $body; return $copy; }
}

/** A URI as slim/psr7 filters and writes it: the path, query and fragment are encoded, the host is lower case, a standard port is none. */
class ModelledUri implements UriInterface, \Stringable
{
    const SUPPORTED_SCHEMES = ['' => null, 'http' => 80, 'https' => 443];
    protected string $scheme = '';
    protected string $user = '';
    protected string $password = '';
    protected string $host = '';
    protected ?int $port = null;
    protected string $path = '';
    protected string $query = '';
    protected string $fragment = '';
    public function __construct(string $scheme = '', string $host = '', ?int $port = null, string $path = '/', string $query = '', string $fragment = '', string $user = '', string $password = '')
    {
        [$this->scheme, $this->host, $this->port, $this->path] = [$this->filterScheme($scheme), $this->filterHost($host), $this->filterPort($port), $this->filterPath($path)];
        [$this->query, $this->fragment, $this->user, $this->password] = [$this->filterQuery($query), $this->filterFragment($fragment), $this->filterUserInfo($user), $this->filterUserInfo($password)];
    }
    public function getScheme(): string { return $this->scheme; }
    public function withScheme($scheme): static { $scheme = $this->filterScheme($scheme); $copy = clone $this; $copy->scheme = $scheme; return $copy; }
    protected function filterScheme($scheme): string
    {
        if (!is_string($scheme)) {
            throw new \InvalidArgumentException('Uri scheme must be a string.');
        }
        $scheme = str_replace('://', '', strtolower($scheme));
        if (!array_key_exists($scheme, self::SUPPORTED_SCHEMES)) {
            throw new \InvalidArgumentException('Uri scheme must be one of: "' . implode('", "', array_keys(self::SUPPORTED_SCHEMES)) . '"');
        }
        return $scheme;
    }
    public function getAuthority(): string
    {
        $userInfo = $this->getUserInfo();
        return ($userInfo !== '' ? $userInfo . '@' : '') . $this->getHost() . ($this->getPort() !== null ? ':' . $this->getPort() : '');
    }
    public function getUserInfo(): string { return $this->user . ($this->password !== '' ? ':' . $this->password : ''); }
    public function withUserInfo($user, $password = null): static
    {
        $copy = clone $this;
        $copy->user = $this->filterUserInfo($user);
        $copy->password = $copy->user !== '' ? $this->filterUserInfo($password) : '';
        return $copy;
    }
    protected function filterUserInfo(?string $info = null): string
    {
        $match = is_string($info) ? preg_replace_callback('/(?:[^%a-zA-Z0-9_\-\.~\pL!\$&\'\(\)\*\+,;=]+|%(?![A-Fa-f0-9]{2}))/', fn ($match) => rawurlencode($match[0]), $info) : '';
        return is_string($match) ? $match : '';
    }
    public function getHost(): string { return $this->host; }
    public function withHost($host): static { $copy = clone $this; $copy->host = $this->filterHost($host); return $copy; }
    protected function filterHost($host): string
    {
        if (!is_string($host)) {
            throw new \InvalidArgumentException('Uri host must be a string');
        }
        if (preg_match('/[\x00-\x20\x7F\/?#@\\\\]/', $host) === 1) {
            throw new \InvalidArgumentException('Invalid host: contains whitespace, a control character, or one of / ? # @ \\');
        }
        if (!(str_starts_with($host, '[') && str_ends_with($host, ']')) && preg_match('/[\[\]:]/', $host) === 1) {
            throw new \InvalidArgumentException('Invalid host: contains a port, or brackets that do not enclose the whole host');
        }
        return strtolower($host);
    }
    public function getPort(): ?int { return $this->port && self::SUPPORTED_SCHEMES[$this->scheme] !== $this->port ? $this->port : null; }
    public function withPort($port): static { $port = $this->filterPort($port); $copy = clone $this; $copy->port = $port; return $copy; }
    protected function filterPort($port): ?int
    {
        if ($port === null) {
            return null;
        }
        if ((int) $port >= 1 && (int) $port <= 65535) {
            return (int) $port;
        }
        throw new \InvalidArgumentException('Uri port must be null or an integer between 1 and 65535 (inclusive)');
    }
    public function getPath(): string { return str_starts_with($this->path, '/') ? '/' . ltrim($this->path, '/') : $this->path; }
    public function withPath($path): static
    {
        if (!is_string($path)) {
            throw new \InvalidArgumentException('Uri path must be a string');
        }
        $copy = clone $this;
        $copy->path = $this->filterPath($path);
        return $copy;
    }
    protected function filterPath($path): string
    {
        $match = preg_replace_callback('/(?:[^a-zA-Z0-9_\-\.~:@&=\+\$,\/;%]+|%(?![A-Fa-f0-9]{2}))/', fn (array $match) => rawurlencode($match[0]), $path);
        return is_string($match) ? $match : '';
    }
    public function getQuery(): string { return $this->query; }
    public function withQuery($query): static { $query = ltrim($this->filterQuery($query), '?'); $copy = clone $this; $copy->query = $query; return $copy; }
    protected function filterQuery($query): string
    {
        if (!is_string($query)) {
            throw new \InvalidArgumentException('Uri query must be a string.');
        }
        $match = preg_replace_callback('/(?:[^a-zA-Z0-9_\-\.~!\$&\'\(\)\*\+,;=%:@\/\?]+|%(?![A-Fa-f0-9]{2}))/', fn ($match) => rawurlencode($match[0]), $query);
        return is_string($match) ? $match : '';
    }
    public function getFragment(): string { return $this->fragment; }
    public function withFragment($fragment): static { $fragment = $this->filterFragment($fragment); $copy = clone $this; $copy->fragment = $fragment; return $copy; }
    protected function filterFragment($fragment): string
    {
        if (!is_string($fragment)) {
            throw new \InvalidArgumentException('Uri fragment must be a string.');
        }
        $match = preg_replace_callback('/(?:[^a-zA-Z0-9_\-\.~!\$&\'\(\)\*\+,;=%:@\/\?]+|%(?![A-Fa-f0-9]{2}))/', fn ($match) => rawurlencode($match[0]), ltrim($fragment, '#'));
        return is_string($match) ? $match : '';
    }
    public function __toString(): string
    {
        $authority = $this->getAuthority();
        $path = $this->path;
        if ($path !== '' && $path[0] !== '/' && $authority !== '') {
            $path = '/' . $path;
        } elseif ($path !== '' && $path[0] === '/' && isset($path[1]) && $path[1] === '/' && $authority === '') {
            $path = '/' . ltrim($path, '/');
        }
        return ($this->scheme !== '' ? $this->scheme . ':' : '') . ($authority !== '' ? '//' . $authority : '') . $path . ($this->query !== '' ? '?' . $this->query : '') . ($this->fragment !== '' ? '#' . $this->fragment : '');
    }
}
class ModelledUriFactory implements UriFactoryInterface
{
    public function createUri(string $uri = ''): UriInterface
    {
        $parts = parse_url($uri);
        if ($parts === false) {
            throw new \InvalidArgumentException('URI cannot be parsed');
        }
        return new ModelledUri($parts['scheme'] ?? '', $parts['host'] ?? '', $parts['port'] ?? null, $parts['path'] ?? '', $parts['query'] ?? '', $parts['fragment'] ?? '', $parts['user'] ?? '', $parts['pass'] ?? '');
    }
}
class ModelledStreamFactory implements StreamFactoryInterface
{
    public function createStream(string $content = ''): StreamInterface { return new ModelledStream($content); }
    public function createStreamFromFile(string $filename, string $mode = 'r'): StreamInterface { \TlaPhp\unsupported('A stream of a file is not modelled: use createStream()'); }
    public function createStreamFromResource($resource): StreamInterface { \TlaPhp\unsupported('A stream of a PHP resource is not modelled: use createStream()'); }
}

/**
 * A server request as slim/psr7 has it. The headers of the server parameters, cookies and uploaded files are not read from the
 * environment. Made by scenarios: `(new ModelledRequest('POST', '/orders'))->withParsedBody([...])`.
 */
class ModelledRequest implements ServerRequestInterface
{
    use ModelledMessage;
    protected string $method;
    protected $uri;
    protected $requestTarget = null;
    protected $queryParams = null;
    protected array $cookies;
    protected array $serverParams;
    protected array $attributes = [];
    protected $parsedBody = null;
    protected array $uploadedFiles;
    public function __construct($method = 'GET', $uri = '/', $headers = null, array $cookies = [], array $serverParams = [], $body = null, array $uploadedFiles = [])
    {
        $this->method = $this->filterMethod($method);
        $this->uri = is_string($uri) ? (new ModelledUriFactory())->createUri($uri) : $uri;
        [$this->headers, $this->cookies, $this->serverParams, $this->body, $this->uploadedFiles] = [$headers ?? new ModelledHeaders(), $cookies, $serverParams, $body ?? new ModelledStream(), $uploadedFiles];
        if (isset($serverParams['SERVER_PROTOCOL'])) {
            $this->protocolVersion = str_replace('HTTP/', '', $serverParams['SERVER_PROTOCOL']);
        }
        if (!$this->headers->hasHeader('Host') || $this->uri->getHost() !== '') {
            $this->headers->setHeader('Host', $this->uri->getHost());
        }
    }
    /** The copy has a stream of its own over the same text and position. */
    public function __clone() { $this->headers = clone $this->headers; $this->body = clone $this->body; }
    public function getMethod(): string { return $this->method; }
    public function withMethod($method): static { $method = $this->filterMethod($method); $copy = clone $this; $copy->method = $method; return $copy; }
    protected function filterMethod($method): string
    {
        if (!is_string($method)) {
            throw new \InvalidArgumentException(sprintf('Unsupported HTTP method; must be a string, received %s', is_object($method) ? get_class($method) : gettype($method)));
        }
        if (preg_match("/^[!#$%&'*+.^_`|~0-9a-z-]+$/i", $method) !== 1) {
            throw new \InvalidArgumentException(sprintf('Unsupported HTTP method "%s" provided', $method));
        }
        return $method;
    }
    public function getRequestTarget(): string
    {
        if ($this->requestTarget) {
            return $this->requestTarget;
        }
        $target = '/' . ltrim($this->uri->getPath(), '/');
        return $this->uri->getQuery() ? $target . '?' . $this->uri->getQuery() : $target;
    }
    public function withRequestTarget($requestTarget): static
    {
        if (!is_string($requestTarget) || preg_match('#\s#', $requestTarget)) {
            throw new \InvalidArgumentException('Invalid request target provided; must be a string and cannot contain whitespace');
        }
        $copy = clone $this;
        $copy->requestTarget = $requestTarget;
        return $copy;
    }
    public function getUri(): UriInterface { return $this->uri; }
    public function withUri(UriInterface $uri, $preserveHost = false): static
    {
        $copy = clone $this;
        $copy->uri = $uri;
        if (!$preserveHost && $uri->getHost() !== '') {
            $copy->headers->setHeader('Host', $uri->getHost());
        } elseif ($uri->getHost() !== '' && !$this->hasHeader('Host') || $this->getHeaderLine('Host') === '') {
            $copy->headers->setHeader('Host', $uri->getHost());
        }
        return $copy;
    }
    public function getCookieParams(): array { return $this->cookies; }
    public function withCookieParams(array $cookies): static { $copy = clone $this; $copy->cookies = $cookies; return $copy; }
    /** The query of the URI, as `parse_str()` reads it, until some other is given. */
    public function getQueryParams(): array
    {
        if (!is_array($this->queryParams)) {
            parse_str($this->uri->getQuery(), $params);
            $this->queryParams = $params;
        }
        return $this->queryParams;
    }
    public function withQueryParams(array $query): static { $copy = clone $this; $copy->queryParams = $query; return $copy; }
    public function getUploadedFiles(): array { return $this->uploadedFiles; }
    public function withUploadedFiles(array $uploadedFiles): static { $copy = clone $this; $copy->uploadedFiles = $uploadedFiles; return $copy; }
    public function getServerParams(): array { return $this->serverParams; }
    public function getAttributes(): array { return $this->attributes; }
    public function getAttribute($name, $default = null) { return $this->attributes[$name] ?? $default; }
    public function withAttribute($name, $value): static { $copy = clone $this; $copy->attributes[$name] = $value; return $copy; }
    public function withoutAttribute($name): static { $copy = clone $this; unset($copy->attributes[$name]); return $copy; }
    public function getParsedBody() { return $this->parsedBody; }
    public function withParsedBody($data): static
    {
        if ($data !== null && !is_object($data) && !is_array($data)) {
            throw new \InvalidArgumentException('Parsed body value must be an array, an object, or null');
        }
        $copy = clone $this;
        $copy->parsedBody = $data;
        return $copy;
    }
}
class ModelledResponse implements ResponseInterface
{
    use ModelledMessage;
    protected int $status = 200;
    protected string $reasonPhrase = '';
    const MESSAGES = [
        100 => 'Continue', 101 => 'Switching Protocols', 102 => 'Processing',
        200 => 'OK', 201 => 'Created', 202 => 'Accepted', 203 => 'Non-Authoritative Information', 204 => 'No Content', 205 => 'Reset Content', 206 => 'Partial Content', 207 => 'Multi-Status', 208 => 'Already Reported', 226 => 'IM Used',
        300 => 'Multiple Choices', 301 => 'Moved Permanently', 302 => 'Found', 303 => 'See Other', 304 => 'Not Modified', 305 => 'Use Proxy', 306 => '(Unused)', 307 => 'Temporary Redirect', 308 => 'Permanent Redirect',
        400 => 'Bad Request', 401 => 'Unauthorized', 402 => 'Payment Required', 403 => 'Forbidden', 404 => 'Not Found', 405 => 'Method Not Allowed', 406 => 'Not Acceptable', 407 => 'Proxy Authentication Required', 408 => 'Request Timeout', 409 => 'Conflict', 410 => 'Gone',
        411 => 'Length Required', 412 => 'Precondition Failed', 413 => 'Request Entity Too Large', 414 => 'Request-URI Too Long', 415 => 'Unsupported Media Type', 416 => 'Requested Range Not Satisfiable', 417 => 'Expectation Failed', 418 => 'I\'m a teapot', 421 => 'Misdirected Request',
        422 => 'Unprocessable Entity', 423 => 'Locked', 424 => 'Failed Dependency', 426 => 'Upgrade Required', 428 => 'Precondition Required', 429 => 'Too Many Requests', 431 => 'Request Header Fields Too Large', 444 => 'Connection Closed Without Response', 451 => 'Unavailable For Legal Reasons', 499 => 'Client Closed Request',
        500 => 'Internal Server Error', 501 => 'Not Implemented', 502 => 'Bad Gateway', 503 => 'Service Unavailable', 504 => 'Gateway Timeout', 505 => 'HTTP Version Not Supported', 506 => 'Variant Also Negotiates', 507 => 'Insufficient Storage', 508 => 'Loop Detected', 510 => 'Not Extended', 511 => 'Network Authentication Required', 599 => 'Network Connect Timeout Error',
    ];
    public function __construct($status = 200, $headers = null, $body = null)
    {
        $this->status = $this->filterStatus($status);
        $this->headers = $headers ?: new ModelledHeaders();
        $this->body = $body ?: new ModelledStream();
    }
    public function getStatusCode(): int { return $this->status; }
    public function withStatus($code, $reasonPhrase = ''): static
    {
        $code = $this->filterStatus($code);
        if (!is_string($reasonPhrase)) {
            throw new \InvalidArgumentException('Response reason phrase must be a string.');
        }
        if (str_contains($reasonPhrase, "\r") || str_contains($reasonPhrase, "\n")) {
            throw new \InvalidArgumentException('Reason phrase contains one of the following prohibited characters: \r \n');
        }
        $copy = clone $this;
        [$copy->status, $copy->reasonPhrase] = [$code, $reasonPhrase];
        return $copy;
    }
    public function getReasonPhrase(): string { return $this->reasonPhrase !== '' ? $this->reasonPhrase : (self::MESSAGES[$this->status] ?? ''); }
    protected function filterStatus($status): int
    {
        if (!is_int($status) || $status < 100 || $status > 599) {
            throw new \InvalidArgumentException('Invalid HTTP status code.');
        }
        return $status;
    }
}
class ModelledResponseFactory implements ResponseFactoryInterface
{
    public function createResponse(int $code = 200, string $reasonPhrase = ''): ResponseInterface
    {
        $response = new ModelledResponse($code);
        return $reasonPhrase !== '' ? $response->withStatus($code, $reasonPhrase) : $response;
    }
}
class ModelledRequestFactory implements RequestFactoryInterface
{
    public function createRequest(string $method, $uri): RequestInterface
    {
        $uri = is_string($uri) ? (new ModelledUriFactory())->createUri($uri) : $uri;
        if (!$uri instanceof UriInterface) {
            throw new \InvalidArgumentException('Parameter 2 of RequestFactory::createRequest() must be a string or a compatible UriInterface.');
        }
        return new ModelledRequest($method, $uri);
    }
}
class ModelledServerRequestFactory implements ServerRequestFactoryInterface
{
    public function createServerRequest(string $method, $uri, array $serverParams = []): ServerRequestInterface
    {
        $uri = is_string($uri) ? (new ModelledUriFactory())->createUri($uri) : $uri;
        if (!$uri instanceof UriInterface) {
            throw new \InvalidArgumentException('URI must either be string or instance of ' . UriInterface::class);
        }
        return new ModelledRequest($method, $uri, new ModelledHeaders(), [], $serverParams, new ModelledStream());
    }
}
}

namespace Psr\Http\Server {
interface RequestHandlerInterface { public function handle(\Psr\Http\Message\ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface; }
interface MiddlewareInterface { public function process(\Psr\Http\Message\ServerRequestInterface $request, RequestHandlerInterface $handler): \Psr\Http\Message\ResponseInterface; }
}

namespace Predis\Response {
interface ResponseInterface {}
class Status implements ResponseInterface, \JsonSerializable
{
    private static array $made = [];
    private $payload;
    private function __construct($payload) { $this->payload = $payload; }
    public static function get($payload) { return self::$made[$payload] ??= new self($payload); }
    public function getPayload() { return $this->payload; }
    public function __toString(): string { return (string) $this->payload; }
    public function jsonSerialize(): mixed { return $this->payload; }
}
class ServerException extends \Exception {}
}
namespace Predis {
interface ClientInterface { const MODELLED_BY = Client::class; }
class Client implements ClientInterface
{
    use \TlaPhp\Php\RedisCommands, \TlaPhp\Php\RedisStructures;
    const FLAVOR = 'predis';
    const MISSING = null;
    const NUMBERS = true;
    const IS_SHARED = true;
    public function __construct($parameters = null, $options = null) {}
    public function set($key, $value, ...$options) { return $this->set_($key, $value, ...self::options_($options)) ? Response\Status::get('OK') : null; }
    public function eval($script, $numkeys, ...$args) { return count($args) === 2 && $numkeys === 1 ? $this->release_($script, ...$args) : \TlaPhp\unsupported('This script in Redis is not modelled'); }
}
}
