<?php

declare(strict_types=1);

// Symfony, as the interpreter of `tla php` runs it. It answers as the
// framework does, and parts follow its code: see THIRD-PARTY.md. What is not here is an error, never ignored.
// This file is read, never executed.

namespace Symfony\Component\HttpKernel\Exception {
interface HttpExceptionInterface extends \Throwable {}
class HttpException extends \RuntimeException implements HttpExceptionInterface
{
    private int $statusCode;
    private array $headers;
    public function __construct(int $statusCode, string $message = '', ?\Throwable $previous = null, array $headers = [], int $code = 0) { [$this->statusCode, $this->headers] = [$statusCode, $headers]; parent::__construct($message, $code, $previous); }
    public function getStatusCode(): int { return $this->statusCode; }
    public function getHeaders(): array { return $this->headers; }
}
class BadRequestHttpException extends HttpException { public function __construct(string $message = '', ?\Throwable $previous = null, int $code = 0, array $headers = []) { parent::__construct(400, $message, $previous, $headers, $code); } }
class AccessDeniedHttpException extends HttpException { public function __construct(string $message = '', ?\Throwable $previous = null, int $code = 0, array $headers = []) { parent::__construct(403, $message, $previous, $headers, $code); } }
class NotFoundHttpException extends HttpException { public function __construct(string $message = '', ?\Throwable $previous = null, int $code = 0, array $headers = []) { parent::__construct(404, $message, $previous, $headers, $code); } }
class ConflictHttpException extends HttpException { public function __construct(string $message = '', ?\Throwable $previous = null, int $code = 0, array $headers = []) { parent::__construct(409, $message, $previous, $headers, $code); } }
class GoneHttpException extends HttpException { public function __construct(string $message = '', ?\Throwable $previous = null, int $code = 0, array $headers = []) { parent::__construct(410, $message, $previous, $headers, $code); } }
class UnprocessableEntityHttpException extends HttpException { public function __construct(string $message = '', ?\Throwable $previous = null, int $code = 0, array $headers = []) { parent::__construct(422, $message, $previous, $headers, $code); } }
class TooManyRequestsHttpException extends HttpException { public function __construct(int|string|null $retryAfter = null, string $message = '', ?\Throwable $previous = null, int $code = 0, array $headers = []) { if ($retryAfter) { $headers['Retry-After'] = $retryAfter; } parent::__construct(429, $message, $previous, $headers, $code); } }
class ServiceUnavailableHttpException extends HttpException { public function __construct(int|string|null $retryAfter = null, string $message = '', ?\Throwable $previous = null, int $code = 0, array $headers = []) { if ($retryAfter) { $headers['Retry-After'] = $retryAfter; } parent::__construct(503, $message, $previous, $headers, $code); } }
}

namespace Symfony\Component\Security\Core\Exception { class AccessDeniedException extends \RuntimeException { public function __construct(string $message = 'Access Denied.') { parent::__construct($message, 403); } } }
namespace Symfony\Component\Security\Core\User { interface UserInterface {} interface PasswordAuthenticatedUserInterface {} }

namespace Symfony\Component\HttpFoundation\File\Exception {
class FileException extends \RuntimeException {}
class NoFileException extends FileException {}
class IniSizeFileException extends FileException {}
class FormSizeFileException extends FileException {}
class PartialFileException extends FileException {}
}

namespace Symfony\Component\HttpFoundation\File {
/** A file that is only a name: nothing is read from the disk, and what is moved is remembered for the other processes. */
class File
{
    private string $path;
    public function __construct(string $path, bool $checkPath = true) { $this->path = $path; }
    public function getPathname(): string { return $this->path; }
    public function getRealPath(): string { return $this->path; }
    public function getPath(): string { return str_contains($this->path, '/') ? dirname($this->path) : ''; }
    public function getFilename(): string { return basename($this->path); }
    public function getBasename(string $suffix = ''): string { return basename($this->path, $suffix); }
    public function getExtension(): string { return pathinfo($this->path, \PATHINFO_EXTENSION); }
    public function isFile(): bool { return true; }
    public function isReadable(): bool { return true; }
    public function getSize(): int { \TlaPhp\note('Uploaded files are names only: each has 1024 bytes, and the type that its name says'); return 1024; }
    public function getContent(): string { \TlaPhp\unsupported('The content of an uploaded file is not modelled: bind a fake to the class that reads it'); }
    public function getMimeType(): ?string { \TlaPhp\note('Uploaded files are names only: each has 1024 bytes, and the type that its name says'); return ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', 'pdf' => 'application/pdf', 'csv' => 'text/csv', 'txt' => 'text/plain', 'zip' => 'application/zip'][strtolower($this->getExtension())] ?? null; }
    public function guessExtension(): ?string { \TlaPhp\note('Uploaded files are names only: each has 1024 bytes, and the type that its name says'); $extension = strtolower($this->getExtension()); return $extension === '' ? null : ($extension === 'jpeg' ? 'jpg' : $extension); }
    public function move(string $directory, ?string $name = null): self
    {
        $target = rtrim($directory, '/\\') . '/' . basename(str_replace('\\', '/', $name ?? $this->getBasename()));
        \TlaPhp\op('file', 'put', ['files', $target, $this->path]);

        return new File($target, false);
    }
    public function __toString(): string { return $this->path; }
}
class UploadedFile extends File
{
    private string $originalName;
    private string $mimeType;
    private int $error;
    public function __construct(string $path, string $originalName, ?string $mimeType = null, ?int $error = null, private bool $test = false)
    {
        $this->originalName = basename(str_replace('\\', '/', $originalName));
        $this->mimeType = $mimeType ?: 'application/octet-stream';
        $this->error = $error ?: \UPLOAD_ERR_OK;
        parent::__construct($path);
    }
    public function getClientOriginalName(): string { return $this->originalName; }
    public function getClientOriginalExtension(): string { return pathinfo($this->originalName, \PATHINFO_EXTENSION); }
    public function getClientMimeType(): string { return $this->mimeType; }
    public function guessClientExtension(): ?string { return $this->guessExtension(); }
    public function getMimeType(): ?string { return (new File($this->originalName))->getMimeType() ?? $this->mimeType; }
    public function guessExtension(): ?string { return (new File($this->originalName))->guessExtension(); }
    public function getError(): int { return $this->error; }
    public function isValid(): bool { return $this->error === \UPLOAD_ERR_OK; }
    public function getErrorMessage(): string { return $this->isValid() ? '' : ($this->error === \UPLOAD_ERR_PARTIAL ? "The file \"{$this->originalName}\" was only partially uploaded." : \TlaPhp\unsupported('The message of this error of an upload is not modelled')); }
    public function move(string $directory, ?string $name = null): File
    {
        if ($this->isValid()) {
            return parent::move($directory, $name);
        }
        $class = [\UPLOAD_ERR_INI_SIZE => Exception\IniSizeFileException::class, \UPLOAD_ERR_FORM_SIZE => Exception\FormSizeFileException::class, \UPLOAD_ERR_PARTIAL => Exception\PartialFileException::class, \UPLOAD_ERR_NO_FILE => Exception\NoFileException::class][$this->error] ?? Exception\FileException::class;

        throw new $class($this->getErrorMessage());
    }
}
}

namespace Symfony\Component\HttpFoundation {
class ParameterBag implements \Countable, \IteratorAggregate
{
    protected array $parameters;
    public function __construct(array $parameters = []) { $this->parameters = $parameters; }
    public function all(?string $key = null): array
    {
        if ($key === null) {
            return $this->parameters;
        }
        if (!is_array($value = $this->parameters[$key] ?? [])) {
            throw new Exception\BadRequestException(sprintf('Unexpected value for parameter "%s": expecting "array", got "%s".', $key, get_debug_type($value)));
        }
        return $value;
    }
    public function keys(): array { return array_map('strval', array_keys($this->parameters)); }
    public function replace(array $parameters = []): void { $this->parameters = $parameters; }
    public function add(array $parameters = []): void { $this->parameters = array_replace($this->parameters, $parameters); }
    public function get(string $key, mixed $default = null): mixed { return array_key_exists($key, $this->parameters) ? $this->parameters[$key] : $default; }
    public function set(string $key, mixed $value): void { $this->parameters[$key] = $value; }
    public function has(string $key): bool { return array_key_exists($key, $this->parameters); }
    public function remove(string $key): void { unset($this->parameters[$key]); }
    public function getString(string $key, string $default = ''): string
    {
        $value = $this->get($key, $default);
        if (!is_scalar($value) && !$value instanceof \Stringable) {
            throw new \UnexpectedValueException(sprintf('Parameter value "%s" cannot be converted to "string".', $key));
        }
        return (string) $value;
    }
    public function getInt(string $key, int $default = 0): int { return $this->filter($key, $default, FILTER_VALIDATE_INT, ['flags' => FILTER_REQUIRE_SCALAR | FILTER_NULL_ON_FAILURE]) ?? throw new \UnexpectedValueException(sprintf('Parameter value "%s" cannot be converted to "int".', $key)); }
    public function getBoolean(string $key, bool $default = false): bool { return $this->filter($key, $default, FILTER_VALIDATE_BOOL, ['flags' => FILTER_REQUIRE_SCALAR | FILTER_NULL_ON_FAILURE]) ?? throw new \UnexpectedValueException(sprintf('Parameter value "%s" cannot be converted to "bool".', $key)); }
    public function getEnum(string $key, string $class, ?\BackedEnum $default = null): ?\BackedEnum { $value = $this->get($key); return $value === null ? $default : $class::from($value); }
    /** Only scalars are filtered: the flags for arrays are not modelled. */
    public function filter(string $key, mixed $default = null, int $filter = FILTER_DEFAULT, mixed $options = []): mixed
    {
        $value = $this->get($key, $default);
        $options = is_array($options) ? $options : ['flags' => $options];
        if (is_array($value) || ($options['flags'] ?? 0) & (FILTER_REQUIRE_ARRAY | FILTER_FORCE_ARRAY)) {
            \TlaPhp\unsupported('Filtering an array with filter() is not modelled');
        }
        if (is_object($value) && !$value instanceof \Stringable) {
            throw new \UnexpectedValueException(sprintf('Parameter value "%s" cannot be filtered.', $key));
        }
        $options['flags'] ??= 0;
        $nullOnFailure = $options['flags'] & FILTER_NULL_ON_FAILURE;
        $options['flags'] |= FILTER_NULL_ON_FAILURE;
        $value = filter_var($value, $filter, $options);
        if ($value !== null || $nullOnFailure) {
            return $value;
        }
        throw new \UnexpectedValueException(sprintf('Parameter value "%s" is invalid and flag "FILTER_NULL_ON_FAILURE" was not set.', $key));
    }
    public function count(): int { return count($this->parameters); }
    public function getIterator(): \Iterator { return new \ArrayIterator($this->parameters); }
}
/** The query, the body and the cookies of a request: scalars only, and the others are the client's fault. */
final class InputBag extends ParameterBag
{
    public function __construct(array $inputs = []) { $this->parameters = []; $this->add($inputs); }
    public function add(array $inputs = []): void { foreach ($inputs as $input => $value) { $this->set($input, $value); } }
    public function replace(array $inputs = []): void { $this->parameters = []; $this->add($inputs); }
    public function set(string $key, mixed $value): void
    {
        if ($value !== null && !is_scalar($value) && !is_array($value) && !$value instanceof \Stringable) {
            throw new \InvalidArgumentException(sprintf('Expected a scalar, or an array as a 2nd argument to "%s()", "%s" given.', 'Symfony\\Component\\HttpFoundation\\InputBag::set', get_debug_type($value)));
        }
        $this->parameters[$key] = $value;
    }
    public function get(string $key, mixed $default = null): string|int|float|bool|null
    {
        if ($default !== null && !is_scalar($default) && !$default instanceof \Stringable) {
            throw new \InvalidArgumentException(sprintf('Expected a scalar value as a 2nd argument to "%s()", "%s" given.', 'Symfony\\Component\\HttpFoundation\\InputBag::get', get_debug_type($default)));
        }
        $value = parent::get($key, $this);
        if ($value !== null && $this !== $value && !is_scalar($value) && !$value instanceof \Stringable) {
            throw new Exception\BadRequestException(sprintf('Input value "%s" contains a non-scalar value.', $key));
        }
        return $this === $value ? $default : $value;
    }
    public function getString(string $key, string $default = ''): string { return (string) $this->get($key, $default); }
    public function getInt(string $key, int $default = 0): int { return $this->filter($key, $default, FILTER_VALIDATE_INT, ['flags' => FILTER_REQUIRE_SCALAR | FILTER_NULL_ON_FAILURE]) ?? throw new Exception\BadRequestException(sprintf('Input value "%s" cannot be converted to "int".', $key)); }
    public function getBoolean(string $key, bool $default = false): bool { return $this->filter($key, $default, FILTER_VALIDATE_BOOL, ['flags' => FILTER_REQUIRE_SCALAR | FILTER_NULL_ON_FAILURE]) ?? throw new Exception\BadRequestException(sprintf('Input value "%s" cannot be converted to "bool".', $key)); }
    public function filter(string $key, mixed $default = null, int $filter = FILTER_DEFAULT, mixed $options = []): mixed
    {
        $value = $this->has($key) ? $this->all()[$key] : $default;
        $options = is_array($options) ? $options : ['flags' => $options];
        if (is_array($value) && !(($options['flags'] ?? 0) & (FILTER_REQUIRE_ARRAY | FILTER_FORCE_ARRAY))) {
            throw new Exception\BadRequestException(sprintf('Input value "%s" contains an array, but "FILTER_REQUIRE_ARRAY" or "FILTER_FORCE_ARRAY" flags were not set.', $key));
        }
        if (is_array($value)) {
            \TlaPhp\unsupported('Filtering an array with filter() is not modelled');
        }
        $options['flags'] ??= 0;
        $nullOnFailure = $options['flags'] & FILTER_NULL_ON_FAILURE;
        $options['flags'] |= FILTER_NULL_ON_FAILURE;
        $value = filter_var($value, $filter, $options);
        if ($value !== null || $nullOnFailure) {
            return $value;
        }
        throw new Exception\BadRequestException(sprintf('Input value "%s" is invalid and flag "FILTER_NULL_ON_FAILURE" was not set.', $key));
    }
}
/** Names are lower case, each has a list of values; get() is the first. */
class HeaderBag implements \Countable, \IteratorAggregate
{
    protected array $headers = [];
    public function __construct(array $headers = []) { foreach ($headers as $key => $values) { $this->set($key, $values); } }
    private static function lower(string $key): string { return strtr($key, '_ABCDEFGHIJKLMNOPQRSTUVWXYZ', '-abcdefghijklmnopqrstuvwxyz'); }
    public function all(?string $key = null): array { return $key === null ? $this->headers : ($this->headers[self::lower($key)] ?? []); }
    public function keys(): array { return array_keys($this->headers); }
    public function replace(array $headers = []): void { $this->headers = []; $this->add($headers); }
    public function add(array $headers): void { foreach ($headers as $key => $values) { $this->set($key, $values); } }
    public function get(string $key, ?string $default = null): ?string
    {
        $values = $this->all($key);
        return $values === [] ? $default : ($values[0] === null ? null : (string) $values[0]);
    }
    public function set(string $key, string|array|null $values, bool $replace = true): void
    {
        $key = self::lower($key);
        if (is_array($values)) {
            $values = array_values($values);
            $this->headers[$key] = $replace || !isset($this->headers[$key]) ? $values : [...$this->headers[$key], ...$values];
        } elseif ($replace || !isset($this->headers[$key])) {
            $this->headers[$key] = [$values];
        } else {
            $this->headers[$key][] = $values;
        }
    }
    public function has(string $key): bool { return array_key_exists(self::lower($key), $this->headers); }
    public function remove(string $key): void { unset($this->headers[self::lower($key)]); }
    public function count(): int { return count($this->headers); }
    public function getIterator(): \Iterator { return new \ArrayIterator($this->headers); }
}
/** Files are given by the scenario as UploadedFile, or as the arrays of $_FILES with one file each. */
class FileBag extends ParameterBag
{
    private const KEYS = ['error', 'name', 'size', 'tmp_name', 'type'];
    public function __construct(array $parameters = []) { $this->replace($parameters); }
    public function replace(array $files = []): void { $this->parameters = []; $this->add($files); }
    public function set(string $key, mixed $value): void
    {
        if (!is_array($value) && !$value instanceof File\UploadedFile) {
            throw new \InvalidArgumentException('An uploaded file must be an array or an instance of UploadedFile.');
        }
        parent::set($key, $this->convertFileInformation($value));
    }
    public function add(array $files = []): void
    {
        foreach ($files as $key => $file) {
            $this->set($key, $file);
        }
    }
    protected function convertFileInformation($file)
    {
        if (!is_array($file)) {
            return $file;
        }
        if (array_diff_key($file, array_flip([...self::KEYS, 'full_path'])) === [] && array_diff(self::KEYS, array_keys($file)) === []) {
            if (is_array($file['name'])) {
                \TlaPhp\unsupported('An array of $_FILES with several files is not modelled: give a list of UploadedFile');
            }

            return $file['error'] === \UPLOAD_ERR_NO_FILE ? null : new File\UploadedFile($file['tmp_name'], $file['full_path'] ?? $file['name'], $file['type'], $file['error'], true);
        }
        $files = array_map(fn ($one) => $this->convertFileInformation($one), $file);

        return array_is_list($files) ? array_filter($files) : $files;
    }
}
class Request
{
    const METHOD_GET = 'GET';
    const METHOD_POST = 'POST';
    const METHOD_PUT = 'PUT';
    const METHOD_PATCH = 'PATCH';
    const METHOD_DELETE = 'DELETE';
    public $query;
    public $request;
    public $attributes;
    public $headers;
    public $cookies;
    public $files;
    protected $content;
    private string $method_ = 'GET';
    public function __construct(array $query = [], array $request = [], array $attributes = [], array $cookies = [], array $files = [], array $server = [], $content = null)
    {
        $this->query = new InputBag($query);
        $this->request = new InputBag($request);
        $this->attributes = new ParameterBag($attributes);
        $this->cookies = new InputBag($cookies);
        $this->files = new FileBag($files);
        $this->headers = new HeaderBag();
        foreach ($server as $key => $value) {
            if (str_starts_with($key, 'HTTP_') || in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH', 'CONTENT_MD5'], true)) {
                $this->headers->set(str_replace('_', '-', strtolower(preg_replace('/^HTTP_/', '', $key))), $value);
            }
        }
        $this->content = $content;
    }
    public static function create(string $uri, string $method = 'GET', array $parameters = [], array $cookies = [], array $files = [], array $server = [], $content = null): static
    {
        $server = array_replace(['HTTP_HOST' => 'localhost', 'HTTP_USER_AGENT' => 'Symfony', 'HTTP_ACCEPT' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8', 'HTTP_ACCEPT_LANGUAGE' => 'en-us,en;q=0.5', 'HTTP_ACCEPT_CHARSET' => 'ISO-8859-1,utf-8;q=0.7,*;q=0.7'], $server);
        $components = parse_url(strlen($uri) !== strcspn($uri, '?#') ? $uri : $uri . '#') ?: \TlaPhp\unsupported('Request::create() with a URI that PHP cannot parse (Symfony says BadRequestException) is not modelled');
        if (isset($components['host'])) {
            $server['HTTP_HOST'] = $components['host'] . (isset($components['port']) ? ':' . $components['port'] : '');
        }
        $method = strtoupper($method);
        $request = $query = [];
        switch ($method) {
            case 'POST':
            case 'PUT':
            case 'DELETE':
            case 'QUERY':
                $server['CONTENT_TYPE'] ??= 'application/x-www-form-urlencoded';
                // no break
            case 'PATCH':
                $request = $parameters;
                break;
            default:
                $query = $parameters;
        }
        if (isset($components['query'])) {
            $fromUri = self::parseQuery(html_entity_decode($components['query']));
            $query = $query ? array_replace($fromUri, $query) : $fromUri;
        }
        $made = new static($query, $request, [], $cookies, $files, $server, $content);
        $made->method_ = $method;
        return $made;
    }
    /** parse_str(), which the interpreter does not have: `a=1&b[]=2&c[k]=3`, with dots and spaces of names as underscores. */
    private static function parseQuery(string $query): array
    {
        $result = [];
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $name = urldecode($name);
            if (preg_match('/^([^\[]+)((?:\[[^\]]*\])+)$/', $name, $match) === 1) {
                preg_match_all('/\[([^\]]*)\]/', $match[2], $keys);
                $path = [strtr($match[1], '. ', '__'), ...$keys[1]];
            } else {
                $path = [strtr($name, '. ', '__')];
            }
            $result = self::setPath($result, $path, urldecode($value));
        }
        return $result;
    }
    private static function setPath(array $array, array $path, string $value): array
    {
        $key = array_shift($path);
        if ($path === []) {
            $key === '' ? $array[] = $value : $array[$key] = $value;
        } elseif ($key === '') {
            $array[] = self::setPath([], $path, $value);
        } else {
            $array[$key] = self::setPath(is_array($array[$key] ?? null) ? $array[$key] : [], $path, $value);
        }
        return $array;
    }
    public function getMethod(): string { return $this->method_; }
    public function isMethod(string $method): bool { return $this->method_ === strtoupper($method); }
    public function getContent(bool $asResource = false) { return (string) $this->content; }
    public function toArray(): array
    {
        if ((string) $this->content === '') {
            throw new Exception\JsonException('Request body is empty.');
        }
        try {
            $content = json_decode($this->content, true, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new Exception\JsonException('Could not decode request body.', $e->getCode(), $e);
        }
        return is_array($content) ? $content : throw new Exception\JsonException(sprintf('JSON content was expected to decode to an array, "%s" returned.', get_debug_type($content)));
    }
    public function getPayload(): InputBag
    {
        if ($this->request->count() > 0) {
            return clone $this->request;
        }
        if ((string) $this->content === '') {
            return new InputBag([]);
        }
        try {
            $content = json_decode($this->content, true, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new Exception\JsonException('Could not decode request body.', $e->getCode(), $e);
        }
        return is_array($content) ? new InputBag($content) : throw new Exception\JsonException(sprintf('JSON content was expected to decode to an array, "%s" returned.', get_debug_type($content)));
    }
    public function getClientIp(): ?string { return '127.0.0.1'; }
}
class Response
{
    const HTTP_OK = 200; const HTTP_CREATED = 201; const HTTP_ACCEPTED = 202; const HTTP_NO_CONTENT = 204; const HTTP_SEE_OTHER = 303; const HTTP_BAD_REQUEST = 400; const HTTP_UNAUTHORIZED = 401; const HTTP_PAYMENT_REQUIRED = 402; const HTTP_FORBIDDEN = 403; const HTTP_NOT_FOUND = 404; const HTTP_CONFLICT = 409; const HTTP_GONE = 410; const HTTP_UNPROCESSABLE_ENTITY = 422; const HTTP_TOO_MANY_REQUESTS = 429; const HTTP_INTERNAL_SERVER_ERROR = 500; const HTTP_BAD_GATEWAY = 502; const HTTP_SERVICE_UNAVAILABLE = 503;
    public $headers;
    protected $content;
    protected $statusCode;
    public function __construct(?string $content = '', int $status = 200, array $headers = []) { $this->headers = new HeaderBag($headers); $this->setContent($content); $this->setStatusCode($status); }
    public function getContent(): string|false { return $this->content; }
    public function setContent(?string $content): static { $this->content = $content ?? ''; return $this; }
    public function getStatusCode(): int { return $this->statusCode; }
    public function setStatusCode(int $code, ?string $text = null): static
    {
        $this->statusCode = $code;
        if ($code < 100 || $code >= 600) {
            throw new \InvalidArgumentException(sprintf('The HTTP status code "%s" is not valid.', $code));
        }
        return $this;
    }
    public function isRedirect(?string $location = null): bool { return in_array($this->statusCode, [201, 301, 302, 303, 307, 308], true) && ($location === null || $location == $this->headers->get('Location')); }
}
/** Without the escaping of what is dangerous in HTML that JSON_HEX_* ask for, as Symfony does by default. */
class JsonResponse extends Response
{
    public function __construct(mixed $data = null, int $status = 200, array $headers = [], bool $json = false)
    {
        parent::__construct('', $status, $headers);
        if ($json && !is_string($data) && !is_numeric($data) && !$data instanceof \Stringable) {
            throw new \TypeError(sprintf('"%s": If $json is set to true, argument $data must be a string or object implementing __toString(), "%s" given.', 'Symfony\\Component\\HttpFoundation\\JsonResponse::__construct', get_debug_type($data)));
        }
        $data ??= new \ArrayObject();
        $this->content = $json ? (string) $data : json_encode($data, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
        if (!$json && json_last_error() !== JSON_ERROR_NONE) {
            throw new \InvalidArgumentException(json_last_error_msg());
        }
        if (!$this->headers->has('Content-Type')) {
            $this->headers->set('Content-Type', 'application/json');
        }
    }
}
class RedirectResponse extends Response
{
    private string $targetUrl;
    public function __construct(string $url, int $status = 302, array $headers = [])
    {
        parent::__construct('', $status, $headers);
        $this->setTargetUrl($url);
        if (!$this->isRedirect()) {
            throw new \InvalidArgumentException(sprintf('The HTTP status code is not a redirect ("%s" given).', $status));
        }
    }
    public function getTargetUrl(): string { return $this->targetUrl; }
    public function setTargetUrl(string $url): static
    {
        if ($url === '') {
            throw new \InvalidArgumentException('Cannot redirect to an empty URL.');
        }
        $this->targetUrl = $url;
        $this->headers->set('Location', $url);
        $this->headers->set('Content-Type', 'text/html; charset=utf-8');
        return $this;
    }
}
}
namespace Symfony\Component\HttpFoundation\Exception {
interface RequestExceptionInterface {}
class BadRequestException extends \UnexpectedValueException implements RequestExceptionInterface {}
class JsonException extends \UnexpectedValueException implements RequestExceptionInterface {}
}

namespace Symfony\Bundle\FrameworkBundle\Controller {
abstract class AbstractController
{
    const NOT_MODELLED = ['setContainer'];
    protected function json(mixed $data, int $status = 200, array $headers = [], array $context = []): \Symfony\Component\HttpFoundation\JsonResponse { return new \Symfony\Component\HttpFoundation\JsonResponse(is_object($data) && !$data instanceof \JsonSerializable ? null : $data, $status, $headers); }
    protected function createNotFoundException(string $message = 'Not Found', ?\Throwable $previous = null) { return new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException($message, $previous); }
    protected function createAccessDeniedException(string $message = 'Access Denied.', ?\Throwable $previous = null) { return new \Symfony\Component\Security\Core\Exception\AccessDeniedException($message); }
    protected function redirectToRoute(string $route, array $parameters = [], int $status = 302) { return new \Symfony\Component\HttpFoundation\RedirectResponse($route, $status); }
    protected function redirect(string $url, int $status = 302) { return new \Symfony\Component\HttpFoundation\RedirectResponse($url, $status); }
    protected function getUser(): ?\Symfony\Component\Security\Core\User\UserInterface { return \TlaPhp\Php\Container::get()->make(\Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage::class)->getToken()?->getUser(); }
    protected function addFlash(string $type, mixed $message): void {}
    protected function isGranted(mixed $attribute, mixed $subject = null): bool { return \TlaPhp\Php\Container::get()->make(\Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface::class)->isGranted($attribute, $subject); }
    protected function denyAccessUnlessGranted(mixed $attribute, mixed $subject = null, string $message = 'Access Denied.'): void
    {
        if (!$this->isGranted($attribute, $subject)) {
            throw $this->createAccessDeniedException($message);
        }
    }
}
}

namespace Symfony\Contracts\Service { interface ResetInterface {} }

namespace Symfony\Contracts\EventDispatcher {
interface EventDispatcherInterface extends \Psr\EventDispatcher\EventDispatcherInterface { const MODELLED_BY = \Symfony\Component\EventDispatcher\EventDispatcher::class; }
class Event implements \Psr\EventDispatcher\StoppableEventInterface { private bool $isStopped = false; public function isPropagationStopped(): bool { return $this->isStopped; } public function stopPropagation(): void { $this->isStopped = true; } }
}
namespace Symfony\Component\EventDispatcher {
interface EventDispatcherInterface extends \Symfony\Contracts\EventDispatcher\EventDispatcherInterface { const MODELLED_BY = EventDispatcher::class; }
interface EventSubscriberInterface { public static function getSubscribedEvents(): array; }
class EventDispatcher implements EventDispatcherInterface
{
    const IS_SHARED = true;
    private array $listeners = [];
    private bool $isDiscovered = false;

    public function addListener(string $eventName, callable|array $listener, int $priority = 0): void { $this->listeners[$eventName][$priority][] = $listener; }
    public function addSubscriber(EventSubscriberInterface $subscriber): void
    {
        foreach ($subscriber::getSubscribedEvents() as $event => $methods) {
            foreach (is_string($methods) ? [[$methods]] : (is_string($methods[0]) ? [$methods] : $methods) as $one) {
                $this->addListener($event, [$subscriber, $one[0]], $one[1] ?? 0);
            }
        }
    }
    /** What RegisterListenersPass does: every `kernel.event_listener` of every service, in the order of the services, then the subscribers. */
    private function discover(): void
    {
        $this->isDiscovered = true;
        $container = \TlaPhp\Php\Container::get();
        $listeners = $subscribers = [];
        foreach (\Symfony\Component\DependencyInjection\ModelledServices::registered() as $class => $service) {
            if (!class_exists($class)) {
                continue;
            }
            $tags = [];
            if ($service['autoconfigure']) {
                $places = [[null, \TlaPhp\attributes($class)]];
                foreach (get_class_methods($class) as $method) {
                    $places[] = [$method, \TlaPhp\attributes($class, $method)];
                }
                foreach ($places as [$method, $attributes]) {
                    foreach ($attributes as [$name, $arguments]) {
                        if ($name === 'Symfony\\Component\\EventDispatcher\\Attribute\\AsEventListener') {
                            if (isset($arguments['dispatcher']) || isset($arguments[3]) || isset($arguments['before']) || isset($arguments[4]) || isset($arguments['after']) || isset($arguments[5])) {
                                \TlaPhp\unsupported("#[AsEventListener] of {$class} with dispatcher, before or after is not modelled");
                            }
                            $tags[] = ['name' => 'kernel.event_listener', 'event' => $arguments['event'] ?? $arguments[0] ?? null, 'method' => $method ?? $arguments['method'] ?? $arguments[1] ?? null, 'priority' => $arguments['priority'] ?? $arguments[2] ?? null];
                        }
                    }
                }
                if (is_subclass_of($class, EventSubscriberInterface::class)) {
                    $subscribers[$class] = true;
                }
            }
            foreach ($service['tags'] as $tag) {
                if ($tag['name'] === 'kernel.event_listener') {
                    $tags[] = $tag;
                } elseif ($tag['name'] === 'kernel.event_subscriber') {
                    $subscribers[$class] = true;
                }
            }
            foreach ($tags as $tag) {
                if (isset($tag['dispatcher']) || isset($tag['before']) || isset($tag['after'])) {
                    \TlaPhp\unsupported("The tag kernel.event_listener of {$class} with dispatcher, before or after is not modelled");
                }
                if (($tag['event'] ?? null) === null) {
                    if (isset($subscribers[$class])) {
                        continue;
                    }
                    $tag['method'] ??= '__invoke';
                    $events = [];
                    $type = \TlaPhp\param_types($class, $tag['method'])[0] ?? null;
                    foreach ($type === null ? [] : explode('|', ltrim((string) ($type['type'] ?? ''), '?')) as $name) {
                        if (!in_array(strtolower($name), ['int', 'string', 'float', 'bool', 'array', 'null', 'mixed', 'callable', 'iterable', 'object', 'self', 'static', 'false', 'true', 'event'], true) && $name !== 'Symfony\\Contracts\\EventDispatcher\\Event' && !str_contains($name, '&')) {
                            $events[] = ltrim($name, '\\');
                        }
                    }
                    if ($events === []) {
                        \TlaPhp\unsupported("The service {$class} must say which event it listens to: the first parameter of {$tag['method']}() has no class, and the tag has no `event`");
                    }
                } else {
                    $events = [$tag['event']];
                }
                foreach ($events as $event) {
                    $method = $tag['method'] ?? null;
                    if ($method === null) {
                        // `on` and the event's name, as RegisterListenersPass spells it
                        $method = 'on' . preg_replace('/[^a-z0-9]/i', '', preg_replace_callback('/(?<=\b|_)[a-z]/i', fn ($match) => strtoupper($match[0]), $event));
                        if (!method_exists($class, $method)) {
                            if (!method_exists($class, '__invoke')) {
                                \TlaPhp\unsupported("None of the {$method} or __invoke methods exist for the service {$class}: Symfony does not build such a container");
                            }
                            $method = '__invoke';
                        }
                    }
                    $listeners[] = [$event, $class, $method, (int) ($tag['priority'] ?? 0)];
                }
            }
        }
        foreach ($listeners as [$event, $class, $method, $priority]) {
            $this->addListener($event, fn ($object, $name, $dispatcher) => $container->make($class)->{$method}($object, $name, $dispatcher), $priority);
        }
        foreach (array_keys($subscribers) as $class) {
            foreach ($class::getSubscribedEvents() as $event => $methods) {
                foreach (is_string($methods) ? [[$methods]] : (is_string($methods[0]) ? [$methods] : $methods) as $one) {
                    $this->addListener($event, fn ($object, $name, $dispatcher) => $container->make($class)->{$one[0]}($object, $name, $dispatcher), $one[1] ?? 0);
                }
            }
        }
    }
    public function dispatch(object $event, ?string $eventName = null): object
    {
        if (!$this->isDiscovered) {
            $this->discover();
        }
        $eventName ??= $event::class;
        $listeners = $this->listeners[$eventName] ?? [];
        krsort($listeners);
        foreach ($listeners as $group) {
            foreach ($group as $listener) {
                if ($event instanceof \Psr\EventDispatcher\StoppableEventInterface && $event->isPropagationStopped()) {
                    return $event;
                }
                is_array($listener) ? $listener[0]->{$listener[1]}($event, $eventName, $this) : $listener($event, $eventName, $this);
            }
        }
        return $event;
    }
}
}

namespace Symfony\Component\Messenger\Stamp {
interface StampInterface {}
class DelayStamp implements StampInterface { private int $delay; public function __construct(int $delay) { $this->delay = $delay; } public function getDelay(): int { return $this->delay; } public static function delayFor(\DateInterval $interval) { $now = new \DateTimeImmutable('now'); return new self(($now->add($interval)->getTimestamp() - $now->getTimestamp()) * 1000); } }
class DispatchAfterCurrentBusStamp implements StampInterface {}
class HandledStamp implements StampInterface { private $result; private string $handlerName; public function __construct(mixed $result, string $handlerName) { [$this->result, $this->handlerName] = [$result, $handlerName]; } public function getResult(): mixed { return $this->result; } public function getHandlerName(): string { return $this->handlerName; } }
class TransportNamesStamp implements StampInterface { public array $names; public function __construct(array|string $transportNames) { $this->names = (array) $transportNames; } public function getTransportNames(): array { return $this->names; } }
final class BusNameStamp implements StampInterface { public function __construct(private string $busName) {} public function getBusName(): string { return $this->busName; } }
final class SentStamp implements StampInterface { public function __construct(private string $senderClass, private ?string $senderAlias = null) {} public function getSenderClass(): string { return $this->senderClass; } public function getSenderAlias(): ?string { return $this->senderAlias; } }
final class ReceivedStamp implements StampInterface { public function __construct(private string $transportName) {} public function getTransportName(): string { return $this->transportName; } }
}

namespace Symfony\Component\Messenger\Exception {
interface ExceptionInterface extends \Throwable {}
interface UnrecoverableExceptionInterface extends \Throwable {}
interface RecoverableExceptionInterface extends \Throwable { public function getRetryDelay(): ?int; }
class RuntimeException extends \RuntimeException implements ExceptionInterface {}
class TransportException extends RuntimeException {}
class LogicException extends \LogicException implements ExceptionInterface {}
class NoHandlerForMessageException extends LogicException {}
class UnrecoverableMessageHandlingException extends RuntimeException implements UnrecoverableExceptionInterface {}
class RecoverableMessageHandlingException extends RuntimeException implements RecoverableExceptionInterface
{
    public function __construct(string $message = '', int $code = 0, ?\Throwable $previous = null, private readonly ?int $retryDelay = null, private readonly bool $forceRetry = true) { parent::__construct($message, $code, $previous); }
    public function getRetryDelay(): ?int { return $this->retryDelay; }
    public function forceRetry(): bool { return $this->forceRetry; }
}
class DelayedMessageHandlingException extends RuntimeException
{
    private array $exceptions;
    private $envelope;
    public function __construct(array $exceptions, $envelope = null)
    {
        [$this->exceptions, $this->envelope] = [$exceptions, $envelope];
        $messages = implode(", \n", array_map(fn ($error) => $error::class . ': ' . $error->getMessage(), $exceptions));
        parent::__construct((count($exceptions) === 1 ? 'A delayed message handler threw an exception' : 'Some delayed message handlers threw an exception') . ": \n\n" . $messages, 0, reset($exceptions));
    }
    public function getEnvelope() { return $this->envelope; }
    public function getWrappedExceptions(?string $class = null, bool $recursive = false): array { return $class === null ? $this->exceptions : array_filter($this->exceptions, fn ($exception) => $exception instanceof $class); }
}
class HandlerFailedException extends RuntimeException
{
    private array $exceptions;
    private $envelope;
    public function __construct($envelope, array $exceptions)
    {
        [$this->envelope, $this->exceptions] = [$envelope, $exceptions];
        $first = reset($exceptions);
        parent::__construct('Handling "' . $envelope->getMessage()::class . '" failed: ' . (count($exceptions) === 1 ? '' : count($exceptions) . ' handlers failed. First failure is: ') . $first->getMessage(), (int) $first->getCode(), $first);
    }
    public function getEnvelope() { return $this->envelope; }
    public function getWrappedExceptions(?string $class = null, bool $recursive = false): array { return $class === null ? $this->exceptions : array_filter($this->exceptions, fn ($exception) => $exception instanceof $class); }
}
}

namespace Symfony\Component\Messenger {

final class Envelope
{
    private object $message;
    private array $stamps = [];
    public function __construct(object $message, array $stamps = []) { $this->message = $message; foreach ($stamps as $stamp) { $this->stamps[$stamp::class][] = $stamp; } }
    public static function wrap(object $message, array $stamps = []): Envelope { return $message instanceof self ? $message->with(...$stamps) : new self($message, $stamps); }
    public function with(Stamp\StampInterface ...$stamps): static { $copy = clone $this; foreach ($stamps as $stamp) { $copy->stamps[$stamp::class][] = $stamp; } return $copy; }
    public function withoutAll(string $stampFqcn): static { $copy = clone $this; unset($copy->stamps[ltrim($stampFqcn, '\\')]); return $copy; }
    public function last(string $stampFqcn): ?Stamp\StampInterface { $stamps = $this->stamps[$stampFqcn] ?? []; return $stamps === [] ? null : $stamps[count($stamps) - 1]; }
    public function all(?string $stampFqcn = null): array { return $stampFqcn === null ? $this->stamps : ($this->stamps[$stampFqcn] ?? []); }
    public function getMessage(): object { return $this->message; }
}

interface MessageBusInterface { const MODELLED_BY = MessageBus::class; public function dispatch(object $message, array $stamps = []): Envelope; }

trait HandleTrait
{
    private MessageBusInterface $messageBus;
    private function handle(object $message, array $stamps = []): mixed
    {
        if (!isset($this->messageBus)) {
            throw new Exception\LogicException(sprintf('You must provide a "%s" instance in the "%s::$messageBus" property, but that property has not been initialized yet.', MessageBusInterface::class, static::class));
        }
        $envelope = $this->messageBus->dispatch($message, $stamps);
        $handled = $envelope->all(Stamp\HandledStamp::class);
        if (!$handled) {
            throw new Exception\LogicException(sprintf('Message of type "%s" was handled zero times. Exactly one handler is expected when using "%s::%s()".', get_debug_type($envelope->getMessage()), static::class, 'handle'));
        }
        if (count($handled) > 1) {
            $handlers = implode(', ', array_map(fn ($stamp) => sprintf('"%s"', $stamp->getHandlerName()), $handled));
            throw new Exception\LogicException(sprintf('Message of type "%s" was handled multiple times. Only one handler is expected when using "%s::%s()", got %d: %s.', get_debug_type($envelope->getMessage()), static::class, 'handle', count($handled), $handlers));
        }
        return $handled[0]->getResult();
    }
}

/** The bus and its worker. What is asynchronous comes from messenger.yaml and #[AsMessage]. */
class MessageBus implements MessageBusInterface
{
    const IS_SHARED = true;
    private static ?array $config = null;
    private static ?array $handlers = null;
    private static ?array $routes = null;
    private bool $isRunning = false;
    private array $later = [];

    private static function config(): array
    {
        if (self::$config === null) {
            $read = \TlaPhp\yaml('config/packages/messenger.yaml');
            if ($read === null) {
                \TlaPhp\note('There is no config/packages/messenger.yaml: messages without #[AsMessage] are handled at once, as Symfony does.');
            }
            self::$config = $read['framework']['messenger'] ?? [];
            foreach (self::$config['buses'] ?? [] as $name => $bus) {
                foreach ($bus['middleware'] ?? [] as $middleware) {
                    if (!in_array($middleware, ['doctrine_transaction', 'doctrine_ping_connection', 'doctrine_close_connection', 'validation'], true)) {
                        \TlaPhp\unsupported('The Messenger middleware ' . (is_string($middleware) ? $middleware : json_encode($middleware)) . ' is not modelled');
                    }
                }
            }
        }
        return self::$config;
    }
    private static function hasTransaction(): bool
    {
        $buses = self::config()['buses'] ?? [];
        $name = self::$config['default_bus'] ?? array_key_first($buses);
        if (count($buses) > 1) {
            \TlaPhp\note("The configuration has several message buses: every message goes through {$name}.");
        }
        return in_array('doctrine_transaction', $buses[$name]['middleware'] ?? [], true);
    }

    /** The name of the bus that messages go through: the default one. */
    private static function defaultBus(): string
    {
        $buses = array_keys(self::config()['buses'] ?? []);
        return self::$config['default_bus'] ?? $buses[0] ?? 'messenger.bus.default';
    }

    /** The types of a message, as HandlersLocator lists them: its class, parents and interfaces, the wildcards of its namespaces, `*`. */
    private static function typesOf(string $class): array
    {
        $types = [$class => $class] + class_parents($class) + class_implements($class);
        $type = $class . '\\*';
        while ($at = strrpos($type, '\\', -3)) {
            $type = substr_replace($type, '\\*', $at);
            $types[$type] = $type;
        }
        return array_values($types + ['*' => '*']);
    }

    /** @return array<string, list<string>> the transports of `routing` by class */
    private static function routes(): array
    {
        if (self::$routes === null) {
            self::$routes = [];
            foreach (self::config()['routing'] ?? [] as $pattern => $senders) {
                $pattern = ltrim((string) $pattern, '\\');
                if ($pattern !== '*' && !class_exists($pattern) && !interface_exists($pattern) && preg_match('/^(?:[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*+\\\\)++\*$/', $pattern) !== 1) {
                    \TlaPhp\unsupported("Symfony does not build this configuration: Invalid Messenger routing configuration: class or interface \"{$pattern}\" not found");
                }
                self::$routes[$pattern] = is_array($senders) ? array_values($senders['senders'] ?? $senders) : [$senders];
            }
        }
        return self::$routes;
    }

    /**
     * SendersLocator: the transports named by a stamp, else those of every type of the message in `routing` (`*` only when nothing
     * else matched), else those of #[AsMessage]. The configuration wins over the attribute: they are not merged.
     *
     * @return list<string>
     */
    private static function senders(Envelope $envelope): array
    {
        $named = $envelope->last(Stamp\TransportNamesStamp::class);
        if ($named !== null) {
            return $named->getTransportNames();
        }
        $message = $envelope->getMessage();
        $found = [];
        foreach (self::typesOf($message::class) as $type) {
            if (str_ends_with($type, '*') && $found !== []) {
                continue;
            }
            foreach (self::routes()[$type] ?? [] as $sender) {
                if (!in_array($sender, $found, true)) {
                    $found[] = $sender;
                }
            }
        }
        if ($found !== []) {
            return $found;
        }
        foreach ([$message::class, ...array_values(class_parents($message)), ...array_values(class_implements($message))] as $class) {
            foreach (\TlaPhp\attributes($class) as [$name, $arguments]) {
                if ($name === 'Symfony\\Component\\Messenger\\Attribute\\AsMessage') {
                    $found = [...$found, ...(array) ($arguments['transport'] ?? $arguments[0] ?? [])];
                }
            }
        }
        return $found;
    }
    private static function dsn(string $transport): string
    {
        $given = self::config()['transports'][$transport] ?? null;
        $dsn = is_array($given) ? ($given['dsn'] ?? '') : (string) $given;
        return preg_match('/^%env\((\w+)\)%$/', $dsn, $match) === 1 ? (\TlaPhp\Php\Container::get()->isGiven($dsn) ? \TlaPhp\Php\Container::get()->make($dsn) : \TlaPhp\dotenv($match[1]) ?? $dsn) : $dsn;
    }
    /** Messages of such a transport appear with the commit of the transaction they were sent in. */
    private static function isInDatabase(string $transport): bool
    {
        $isInDatabase = str_starts_with(self::dsn($transport), 'doctrine://');
        \TlaPhp\note($isInDatabase ? "The transport {$transport} is a table of the database: what is sent in a transaction appears with its commit." : "The transport {$transport} is outside of the database: what is sent in a transaction can be handled before its commit.");
        return $isInDatabase;
    }
    /** After how long a transport gives a message to another worker. It does not count how often. */
    private static function lease(string $transport): array
    {
        $dsn = self::dsn($transport);
        if (preg_match('~^(doctrine|rediss?|valkeys?):~', $dsn) !== 1) {
            return ['counts' => false];
        }
        $given = self::config()['transports'][$transport] ?? null;
        $seconds = preg_match('/[?&]redeliver_timeout=(\d+)/', $dsn, $match) === 1 ? $match[1] : (is_array($given) ? $given['options']['redeliver_timeout'] ?? null : null);
        return ['seconds' => (int) ($seconds ?? 3600), 'name' => 'redeliver_timeout', 'counts' => false];
    }
    private static function isSync(string $transport): bool
    {
        $given = self::config()['transports'][$transport] ?? null;
        $dsn = self::dsn($transport);
        return str_starts_with($dsn, 'sync://') || ($given === null && $transport === 'sync');
    }

    /**
     * What MessengerPass makes of the `messenger.message_handler` tags, from #[AsMessageHandler] and from services.yaml.
     *
     * @return array<string, list<array{int, string, string, ?string, ?string}>> by handled type: priority, class, method, from transport, bus; by priority, then in order of the services
     */
    private static function registry(): array
    {
        if (self::$handlers !== null) {
            return self::$handlers;
        }
        $names = ['bus', 'fromTransport', 'handles', 'method', 'priority', 'sign', 'transport', 'before', 'after'];
        $handlers = [];
        foreach (\Symfony\Component\DependencyInjection\ModelledServices::registered() as $class => $service) {
            if (!class_exists($class)) {
                continue;
            }
            $given = [];
            if ($service['autoconfigure']) {
                $places = [[null, \TlaPhp\attributes($class)]];
                foreach (get_class_methods($class) as $method) {
                    $places[] = [$method, \TlaPhp\attributes($class, $method)];
                }
                foreach ($places as [$method, $attributes]) {
                    foreach ($attributes as [$name, $arguments]) {
                        if ($name === 'Symfony\\Component\\Messenger\\Attribute\\AsMessageHandler') {
                            $options = [];
                            foreach ($arguments as $key => $value) {
                                $options[is_int($key) ? $names[$key] : $key] = $value;
                            }
                            $given[] = $method === null ? $options : ['method' => $method] + $options;
                        }
                    }
                }
            }
            foreach ($service['tags'] as $tag) {
                if ($tag['name'] === 'messenger.message_handler') {
                    unset($tag['name']);
                    $tag['fromTransport'] = $tag['from_transport'] ?? null;
                    unset($tag['from_transport']);
                    $given[] = $tag;
                }
            }
            foreach ($given as $options) {
                foreach (['sign', 'transport', 'before', 'after'] as $unknown) {
                    if (!empty($options[$unknown])) {
                        \TlaPhp\unsupported("The handler {$class} has the option `{$unknown}`, which is not modelled");
                    }
                }
                $method = $options['method'] ?? '__invoke';
                if (isset($options['handles'])) {
                    $types = [ltrim($options['handles'], '\\')];
                } else {
                    $type = \TlaPhp\param_types($class, $method)[0]['type'] ?? null;
                    $types = [];
                    foreach ($type === null ? [] : explode('|', ltrim($type, '?')) as $name) {
                        if (!in_array(strtolower($name), ['int', 'string', 'float', 'bool', 'array', 'null', 'mixed', 'callable', 'iterable', 'object', 'false', 'true'], true) && !str_contains($name, '&')) {
                            $types[] = ltrim($name, '\\');
                        }
                    }
                    if ($types === []) {
                        \TlaPhp\unsupported("The handler {$class}::{$method}() must have a class as its first parameter, or `handles`: Symfony does not build such a container");
                    }
                }
                foreach ($types as $type) {
                    $handlers[$type][] = [(int) ($options['priority'] ?? 0), $class, $method, $options['fromTransport'] ?? null, $options['bus'] ?? null];
                }
            }
        }
        foreach ($handlers as $type => $list) {
            usort($list, fn ($a, $b) => $b[0] <=> $a[0]);
            $handlers[$type] = $list;
        }
        return self::$handlers = $handlers;
    }

    /** @return list<array{string, string}> class and method of the handlers of a message, in the order of HandlersLocator: by type, then by priority */
    private static function handlersOf(Envelope $envelope): array
    {
        $received = $envelope->last(Stamp\ReceivedStamp::class)?->getTransportName();
        $found = $seen = [];
        foreach (self::typesOf($envelope->getMessage()::class) as $type) {
            foreach (self::registry()[$type] ?? [] as [, $class, $method, $from, $bus]) {
                if ($bus !== null && count(self::config()['buses'] ?? []) > 1) {
                    \TlaPhp\unsupported("The handler {$class} is for the bus {$bus}: which bus a dispatch goes through is not modelled when there are several");
                }
                if (($from !== null && $received !== null && $from !== $received) || ($bus !== null && $bus !== self::defaultBus())) {
                    continue;
                }
                if (!in_array($name = "{$class}::{$method}", $seen, true)) {
                    $seen[] = $name;
                    $found[] = [$class, $method];
                }
            }
        }
        return $found;
    }

    /** Runs a message through the middleware that Symfony puts around every bus. */
    public function dispatch(object $message, array $stamps = []): Envelope
    {
        $envelope = Envelope::wrap($message, $stamps);
        return $this->pass($envelope->last(Stamp\BusNameStamp::class) === null ? $envelope->with(new Stamp\BusNameStamp(self::defaultBus())) : $envelope);
    }

    /**
     * DispatchAfterCurrentBusMiddleware: messages with its stamp wait for the end of the
     * outermost dispatch, whose failure drops them.
     */
    private function pass(Envelope $envelope): Envelope
    {
        if ($envelope->last(Stamp\DispatchAfterCurrentBusStamp::class) !== null) {
            if ($this->isRunning) {
                $this->later[] = $envelope;
                return $envelope;
            }
            $envelope = $envelope->withoutAll(Stamp\DispatchAfterCurrentBusStamp::class);
        }
        if ($this->isRunning) {
            $waiting = count($this->later);
            try {
                return $this->send($envelope);
            } catch (\Throwable $error) {
                $this->later = array_slice($this->later, 0, $waiting);
                throw $error;
            }
        }
        $this->isRunning = true;
        try {
            $returned = $this->send($envelope);
        } catch (\Throwable $error) {
            $isDropping = $this->later !== [];
            $this->later = [];
            $this->isRunning = false;
            // A retry must run every handler again, so that they dispatch what was dropped.
            throw $isDropping && $error instanceof Exception\HandlerFailedException
                ? new Exception\HandlerFailedException($error->getEnvelope()->withoutAll(Stamp\HandledStamp::class), $error->getWrappedExceptions())
                : $error;
        }
        $errors = [];
        while ($this->later !== []) {
            $next = array_shift($this->later);
            $waiting = count($this->later);
            try {
                $this->send($next);
            } catch (\Throwable $error) {
                $errors[] = $error;
                $this->later = array_slice($this->later, 0, $waiting);
            }
        }
        $this->isRunning = false;
        return $errors === [] ? $returned : throw new Exception\DelayedMessageHandlingException($errors, $returned);
    }
    /** SendMessageMiddleware: a received message is handled; otherwise it goes to each of its transports, and is handled when it has none. */
    private function send(Envelope $envelope): Envelope
    {
        $senders = $envelope->last(Stamp\ReceivedStamp::class) === null ? self::senders($envelope) : [];
        if ($senders === []) {
            return $this->handle_($envelope);
        }
        $message = $envelope->getMessage();
        $delay = $envelope->last(Stamp\DelayStamp::class);
        foreach ($senders as $transport) {
            if (self::isSync($transport)) {
                $envelope = $this->handle_($envelope->with(new Stamp\ReceivedStamp($transport)));
                continue;
            }
            $name = substr($message::class, (strrpos($message::class, '\\') ?: -1) + 1);
            $give = fn () => \TlaPhp\op('push', $name, ['runner' => self::class, 'class' => $message::class, 'body' => ['message' => \TlaPhp\freeze($message), 'transport' => $transport]], $delay === null ? 0 : (int) ceil($delay->getDelay() / 1000), self::isInDatabase($transport), self::lease($transport));
            self::isInDatabase($transport) ? $give() : \TlaPhp\Php\Model::ask_("give the queue {$name}", $give, fn () => new Exception\TransportException('The queue did not answer'), false);
            $class = self::senderClass($transport);
            $envelope = $class === null ? $envelope : $envelope->with(new Stamp\SentStamp($class, $transport));
        }
        return $envelope;
    }
    /** The class of the sender that SentStamp names, for the transports that are known. */
    private static function senderClass(string $transport): ?string
    {
        $dsn = self::dsn($transport);
        return match (true) {
            str_starts_with($dsn, 'doctrine:') => 'Symfony\\Component\\Messenger\\Bridge\\Doctrine\\Transport\\DoctrineTransport',
            str_starts_with($dsn, 'in-memory:') => 'Symfony\\Component\\Messenger\\Transport\\InMemory\\InMemoryTransport',
            default => null,
        };
    }
    /** Runs the handlers here, inside the transaction of the middleware if there is one. */
    public function handle_(Envelope $envelope): Envelope
    {
        $message = $envelope->getMessage();
        $handlers = self::handlersOf($envelope);
        if ($handlers === []) {
            throw new Exception\NoHandlerForMessageException('No handler for message "' . $message::class . '".');
        }
        $manager = self::hasTransaction() ? \TlaPhp\Php\Container::get()->make(\Doctrine\ORM\EntityManager::class) : null;
        $manager?->getConnection()->beginTransaction();
        try {
            $errors = [];
            $done = array_map(fn ($stamp) => $stamp->getHandlerName(), $envelope->all(Stamp\HandledStamp::class));
            foreach ($handlers as [$class, $method]) {
                $name = "{$class}::{$method}";
                if (in_array($name, $done, true)) {
                    continue;
                }
                try {
                    $envelope = $envelope->with(new Stamp\HandledStamp(\TlaPhp\Php\Container::get()->make($class)->{$method}($message), $name));
                } catch (\Throwable $error) {
                    $errors[$name] = $error;
                }
            }
            if ($errors !== []) {
                throw new Exception\HandlerFailedException($envelope, $errors);
            }
            $manager?->flush();
            $manager?->getConnection()->commit();
        } catch (\Throwable $error) {
            if ($manager !== null && $manager->getConnection()->isTransactionActive()) {
                $manager->getConnection()->rollBack();
            }
            // What the handlers that succeeded did was rolled back too.
            throw $manager !== null && $error instanceof Exception\HandlerFailedException
                ? new Exception\HandlerFailedException($error->getEnvelope()->withoutAll(Stamp\HandledStamp::class), $error->getWrappedExceptions())
                : $error;
        }
        return $envelope;
    }

    /** RetryDecider::decideFromException(): true to retry, false not to, null to leave it to the strategy. */
    private static function decide(\Throwable $error): ?bool
    {
        $forces = fn ($e) => $e instanceof Exception\RecoverableExceptionInterface && (!method_exists($e, 'forceRetry') || $e->forceRetry());
        if ($forces($error)) {
            return true;
        }
        if ($error instanceof Exception\HandlerFailedException) {
            $none = true;
            foreach ($error->getWrappedExceptions() as $nested) {
                if ($forces($nested)) {
                    return true;
                }
                if (!$nested instanceof Exception\UnrecoverableExceptionInterface) {
                    $none = false;
                    break;
                }
            }
            if ($none) {
                return false;
            }
        }
        return $error instanceof Exception\UnrecoverableExceptionInterface ? false : null;
    }
    /** RetryDecider::getDelayFromException(): the shortest delay in milliseconds that a recoverable exception asks for. */
    private static function askedDelay(\Throwable $error): ?int
    {
        $delay = $error instanceof Exception\RecoverableExceptionInterface ? $error->getRetryDelay() : null;
        foreach ($error instanceof Exception\HandlerFailedException ? $error->getWrappedExceptions() : [] as $nested) {
            $asked = $nested instanceof Exception\RecoverableExceptionInterface ? $nested->getRetryDelay() : null;
            if ($asked !== null && $asked >= 0 && $asked < ($delay ?? PHP_INT_MAX)) {
                $delay = $asked;
            }
        }
        return $delay;
    }

    /** What messenger:consume does with one message. */
    public static function work(array $body, int $attempts, array $entry): void
    {
        $bus = \TlaPhp\Php\Container::get()->make(self::class);
        $envelope = new Envelope(\TlaPhp\thaw($body['message']), [new Stamp\ReceivedStamp($body['transport']), ...array_map(fn ($name) => new Stamp\HandledStamp(null, $name), $body['handled'] ?? [])]);
        try {
            $bus->pass($envelope);
        } catch (\Throwable $error) {
            $retry = self::config()['transports'][$body['transport']]['retry_strategy'] ?? [];
            if (isset($retry['service'])) {
                \TlaPhp\unsupported('A retry strategy that is a service is not modelled');
            }
            // The retry skips the handlers that succeeded, by the stamps on the envelope of the exception.
            $envelope = match (true) {
                $error instanceof Exception\HandlerFailedException => $error->getEnvelope(),
                $error instanceof Exception\DelayedMessageHandlingException => $envelope->withoutAll(Stamp\HandledStamp::class),
                default => $envelope,
            };
            $entry['job']['body']['handled'] = array_map(fn ($stamp) => $stamp->getHandlerName(), $envelope->all(Stamp\HandledStamp::class));
            if (self::decide($error) ?? $attempts <= ($retry['max_retries'] ?? 3)) {
                \TlaPhp\op('job_release', $entry, (int) ceil(self::waiting($error, $attempts, $retry) / 1000));
            } else {
                \TlaPhp\op('job_fail', $entry);
            }
            throw $error;
        }
    }
    /** MultiplierRetryStrategy::getWaitingTime() in milliseconds, unless the exception asks for another. */
    private static function waiting(\Throwable $error, int $attempts, array $retry): int|float
    {
        $asked = self::askedDelay($error);
        if ($asked !== null) {
            return $asked;
        }
        if (($retry['jitter'] ?? 0.1) > 0) {
            \TlaPhp\note('Symfony varies each retry delay by up to ' . (int) (($retry['jitter'] ?? 0.1) * 100) . ' %; the model waits the delay exactly.');
        }
        $delay = ($retry['delay'] ?? 1000) * ($retry['multiplier'] ?? 2) ** ($attempts - 1);
        $max = $retry['max_delay'] ?? 0;
        return $max !== 0 && $delay > $max ? $max : $delay;
    }
}
}

namespace Symfony\Component\Lock\Exception {
interface ExceptionInterface extends \Throwable {}
class LockConflictedException extends \RuntimeException implements ExceptionInterface {}
class LockAcquiringException extends \RuntimeException implements ExceptionInterface {}
class LockReleasingException extends \RuntimeException implements ExceptionInterface {}
class LockExpiredException extends \RuntimeException implements ExceptionInterface {}
class InvalidArgumentException extends \InvalidArgumentException implements ExceptionInterface {}
}
namespace Symfony\Component\Lock {
interface LockInterface {}
interface SharedLockInterface extends LockInterface {}
interface PersistingStoreInterface {}
interface BlockingStoreInterface extends PersistingStoreInterface {}
/** Released by release(), or when nothing refers to its object any more: Lock::__destruct, and a flock with its file handle. */
class Lock implements SharedLockInterface
{
    private string $name;
    private int $seconds;
    private string $token;
    private bool $isMine = false;
    public function __destruct()
    {
        if ($this->isMine && ($this->autoRelease || $this->isOfProcess)) {
            $this->free_('nothing refers to its object any more');
        }
    }
    public function __construct(string $name, private ?float $ttl, private bool $autoRelease = true, private bool $isOfProcess = false) { [$this->name, $this->seconds, $this->token] = [$name, $isOfProcess ? 0 : (int) ceil($ttl ?? 0), \TlaPhp\token()]; }
    public function acquire(bool $blocking = false): bool
    {
        if ($this->isMine && $this->isAcquired()) {
            // The store gets the same key again and agrees; with a ttl, Lock::acquire() calls refresh().
            if (!$this->isOfProcess && $this->seconds > 0) {
                \TlaPhp\op('lock_refresh', $this->name, $this->token, $this->seconds);
            }
            return true;
        }
        if ($blocking) {
            // It waits as long as it takes, so there is no step while it is taken.
            \TlaPhp\op('lock_wait', $this->name, $this->token, $this->seconds, $this->isOfProcess);
            return $this->isMine = true;
        }
        return $this->isMine = \TlaPhp\op('lock_get', $this->name, $this->token, $this->seconds, $this->isOfProcess);
    }
    public function release(): void { $this->free_(); }
    private function free_(string $why = ''): void { \TlaPhp\op('lock_release', $this->name, $this->token, $why); $this->isMine = false; }
    public function isAcquired(): bool { return $this->isMine && \TlaPhp\op('cache_lock_owner', $this->name) === $this->token; }
    public function refresh(?float $ttl = null): void
    {
        if (!($ttl ??= $this->ttl)) {
            throw new \Symfony\Component\Lock\Exception\InvalidArgumentException('You have to define an expiration duration.');
        }
        // Flock and semaphore have nothing to put off; the others say no when the lock is not theirs.
        if (!$this->isOfProcess && !\TlaPhp\op('lock_refresh', $this->name, $this->token, (int) ceil($ttl))) {
            throw new \Symfony\Component\Lock\Exception\LockConflictedException();
        }
    }
    public function acquireRead(bool $blocking = false): bool { \TlaPhp\unsupported('acquireRead() is not modelled'); }
}
class LockFactory
{
    private bool $isOfProcess;
    public function __construct(?PersistingStoreInterface $store = null) { $this->isOfProcess = $store === null ? self::isConfigured() : $store instanceof Store\ModelledProcessStore; }
    /** Whether the store of lock.yaml keeps a lock for as long as its process or connection lasts, whatever its ttl. */
    private static function isConfigured(): bool
    {
        $given = null;
        foreach (['config/packages/prod/lock.yaml', 'config/packages/lock.yaml', 'config/packages/framework.yaml'] as $file) {
            $config = \TlaPhp\yaml($file);
            $given ??= $config['when@prod']['framework']['lock'] ?? $config['framework']['lock'] ?? null;
        }
        $given = is_array($given) ? $given['resources'] ?? $given : $given;
        $given = is_array($given) ? $given['default'] ?? reset($given) : $given;
        $dsn = (string) (is_array($given) ? reset($given) : $given);
        $dsn = preg_match('/^%env\((\w+)\)%$/', $dsn, $match) === 1 ? \TlaPhp\dotenv($match[1]) ?? $dsn : $dsn;
        if (str_starts_with($dsn, 'null')) {
            \TlaPhp\unsupported('The store null of locks is not modelled');
        }
        if (preg_match('/^[a-z]/', $dsn) !== 1) {
            // To say that a lock is held when it is not would hide an error.
            \TlaPhp\note('Nothing says which store the locks have (config/packages/lock.yaml, LOCK_DSN in .env): they run out after their ttl, as in Redis. Those of flock and semaphore, which Symfony takes without a configuration, last until their process ends.');
            return false;
        }
        $isOfProcess = preg_match('/^(flock|semaphore|in-memory|zookeeper|[a-z0-9]+\+advisory)/', $dsn) === 1;
        $name = preg_split('/:/', $dsn)[0];
        \TlaPhp\note($isOfProcess ? "The store of locks is {$name}: its locks last until their process ends, and their ttl does nothing." : "The store of locks is {$name}: a lock runs out after its ttl.");
        return $isOfProcess;
    }
    public function createLock(string $resource, ?float $ttl = 300.0, bool $autoRelease = true): SharedLockInterface { return new Lock($resource, $ttl, $autoRelease, $this->isOfProcess); }
    public function setLogger($logger) {}
}
}

namespace Symfony\Component\Lock\Store {
/** What a store does is in the locks: here only how long they last. */
abstract class ModelledStore implements \Symfony\Component\Lock\PersistingStoreInterface { public function __construct(...$arguments) {} }
abstract class ModelledProcessStore extends ModelledStore {}
class FlockStore extends ModelledProcessStore {}
class SemaphoreStore extends ModelledProcessStore {}
class InMemoryStore extends ModelledProcessStore { public function __construct(...$arguments) { \TlaPhp\unsupported('InMemoryStore is of one process: not modelled'); } }
class MysqlStore extends ModelledProcessStore {}
class PostgreSqlStore extends ModelledProcessStore {}
class DoctrineDbalMysqlStore extends ModelledProcessStore {}
class DoctrineDbalPostgreSqlStore extends ModelledProcessStore {}
class ZookeeperStore extends ModelledProcessStore {}
class RedisStore extends ModelledStore {}
class MemcachedStore extends ModelledStore {}
class PdoStore extends ModelledStore {}
class DoctrineDbalStore extends ModelledStore {}
class MongoDbStore extends ModelledStore {}
}

namespace Symfony\Contracts\Cache {
interface ItemInterface extends \Psr\Cache\CacheItemInterface {}
interface CacheInterface { const MODELLED_BY = \Symfony\Component\Cache\Adapter\ModelledPool::class; }
interface TagAwareCacheInterface extends CacheInterface { const MODELLED_BY = \Symfony\Component\Cache\Adapter\ModelledPool::class; }
}
namespace Psr\Cache {
interface CacheItemInterface {}
interface CacheItemPoolInterface { const MODELLED_BY = \Symfony\Component\Cache\Adapter\ModelledPool::class; }
}
namespace Symfony\Component\Cache\Exception { class InvalidArgumentException extends \InvalidArgumentException {} }
namespace Symfony\Component\Cache\Adapter {
class ModelledItem implements \Symfony\Contracts\Cache\ItemInterface
{
    private string $key;
    private $value;
    private bool $isHit;
    public ?int $seconds_ = null;
    public function __construct(string $key, mixed $value, bool $isHit) { [$this->key, $this->value, $this->isHit] = [$key, $value, $isHit]; }
    public function getKey(): string { return $this->key; }
    public function get(): mixed { return $this->value; }
    public function isHit(): bool { return $this->isHit; }
    public function set(mixed $value): static { $this->value = $value; return $this; }
    /** CacheItem::validateKey(): what every method that takes a key does first. */
    public static function validateKey(mixed $key): string
    {
        if (!is_string($key)) {
            throw new \Symfony\Component\Cache\Exception\InvalidArgumentException(sprintf('Cache key must be string, "%s" given.', get_debug_type($key)));
        }
        if ($key === '') {
            throw new \Symfony\Component\Cache\Exception\InvalidArgumentException('Cache key length must be greater than zero.');
        }
        if (strpbrk($key, '{}()/\@:') !== false) {
            throw new \Symfony\Component\Cache\Exception\InvalidArgumentException(sprintf('Cache key "%s" contains reserved characters "%s".', $key, '{}()/\@:'));
        }
        return $key;
    }
    public function expiresAfter(mixed $time): static
    {
        if ($time === null) {
            $this->seconds_ = null;
        } elseif ($time instanceof \DateInterval) {
            $now = new \DateTimeImmutable('now');
            $this->seconds_ = $now->add($time)->getTimestamp() - $now->getTimestamp();
        } elseif (is_int($time)) {
            $this->seconds_ = $time;
        } else {
            throw new \Symfony\Component\Cache\Exception\InvalidArgumentException(sprintf('Expiration date must be an integer, a DateInterval or null, "%s" given.', get_debug_type($time)));
        }
        return $this;
    }
    public function expiresAt(?\DateTimeInterface $expiration): static { $this->seconds_ = $expiration === null ? null : $expiration->getTimestamp() - time(); return $this; }
    public function tag(string|iterable $tags): static { \TlaPhp\unsupported('Cache tags are not modelled'); }
}
class ModelledPool implements \Symfony\Contracts\Cache\TagAwareCacheInterface, \Psr\Cache\CacheItemPoolInterface
{
    const IS_SHARED = true;
    private array $computing = [];
    public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
    {
        if ($beta !== null && $beta < 0) {
            throw new \Symfony\Component\Cache\Exception\InvalidArgumentException(sprintf('Argument "$beta" provided to "%s::get()" must be a positive number, %f given.', static::class, $beta));
        }
        ModelledItem::validateKey($key);
        $kept = \TlaPhp\op('cache_get', $key);
        if ($kept !== null && $beta !== INF) {
            return \TlaPhp\thaw($kept['value']);
        }
        $item = new ModelledItem($key, $kept === null ? null : \TlaPhp\thaw($kept['value']), $kept !== null);
        $save = true;
        // Neither locked nor saved, as in Symfony.
        if (isset($this->computing[$key])) {
            return $callback($item, $save);
        }
        \TlaPhp\note('Two processes may compute the same cache item at once here, as on two servers or from the command line. Under php-fpm on one server, Symfony makes the second wait for the first.');
        $this->computing[$key] = true;
        try {
            $value = $callback($item, $save);
        } finally {
            unset($this->computing[$key]);
        }
        if ($save) {
            $this->put($key, $value, $item->seconds_);
        }
        if ($item->seconds_ !== null && $beta !== 0.0) {
            \TlaPhp\note("Symfony may compute a cache item that expires again shortly before that; this was not tried.");
        }
        return $value;
    }
    /** An item that expires now or before is not kept, and the one that was is deleted. */
    private function put(string $key, mixed $value, ?int $seconds): bool
    {
        if ($seconds !== null && $seconds <= 0) {
            \TlaPhp\op('cache_forget', $key);
            return true;
        }
        return \TlaPhp\op('cache_put', $key, ['value' => \TlaPhp\freeze($value)], $seconds);
    }
    public function getItem(string $key): \Psr\Cache\CacheItemInterface { ModelledItem::validateKey($key); $kept = \TlaPhp\op('cache_get', $key); return new ModelledItem($key, $kept === null ? null : \TlaPhp\thaw($kept['value']), $kept !== null); }
    public function hasItem(string $key): bool { ModelledItem::validateKey($key); return \TlaPhp\op('cache_get', $key) !== null; }
    public function save(\Psr\Cache\CacheItemInterface $item): bool { return $this->put($item->getKey(), $item->get(), $item->seconds_); }
    public function delete(string $key): bool { ModelledItem::validateKey($key); \TlaPhp\op('cache_forget', $key); return true; }
    public function deleteItem(string $key): bool { return $this->delete($key); }
}
}

namespace Symfony\Component\Uid {
abstract class AbstractUid implements \Stringable, \JsonSerializable
{
    protected string $uid;
    public function __construct(string $uid) { $this->uid = $uid; }
    public static function fromString(string $uid): static { return new static($uid); }
    public function toRfc4122(): string { return $this->uid; }
    public function toString(): string { return $this->uid; }
    public function toBase32(): string { return $this->uid; }
    public function equals(mixed $other): bool { return $other instanceof self && $other->uid === $this->uid; }
    public function __toString(): string { return $this->uid; }
    public function jsonSerialize(): string { return $this->uid; }
}
class Uuid extends AbstractUid
{
    private static function make(string $version): static { $text = \TlaPhp\token(); return new static(substr($text, 0, 8) . '-' . substr($text, 8, 4) . "-{$version}" . substr($text, 13, 3) . '-a' . substr($text, 17, 3) . '-' . substr($text, 20, 12)); }
    public static function v4(): static { return self::make('4'); }
    public static function v6(): static { return self::make('6'); }
    public static function v7(): static { return self::make('7'); }
    public static function isValid(string $uuid): bool { return preg_match('/^[\da-f]{8}(-[\da-f]{4}){3}-[\da-f]{12}$/i', $uuid) === 1; }
}
class UuidV4 extends Uuid {}
class UuidV7 extends Uuid {}
class Ulid extends AbstractUid { public function __construct(?string $ulid = null) { parent::__construct($ulid ?? strtoupper(substr(\TlaPhp\token(), 0, 26))); } }
}

namespace Symfony\Contracts\HttpClient\Exception {
interface ExceptionInterface extends \Throwable {}
interface TransportExceptionInterface extends ExceptionInterface {}
interface HttpExceptionInterface extends ExceptionInterface {}
interface ClientExceptionInterface extends HttpExceptionInterface {}
interface ServerExceptionInterface extends HttpExceptionInterface {}
interface RedirectionExceptionInterface extends HttpExceptionInterface {}
interface DecodingExceptionInterface extends ExceptionInterface {}
}
namespace Symfony\Component\HttpClient\Exception {
class TransportException extends \RuntimeException implements \Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface {}
class ClientException extends \RuntimeException implements \Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface { private $response; public function __construct($response) { $this->response = $response; parent::__construct("HTTP {$response->getStatusCode()} returned.", $response->getStatusCode()); } public function getResponse() { return $this->response; } }
class ServerException extends \RuntimeException implements \Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface { private $response; public function __construct($response) { $this->response = $response; parent::__construct("HTTP {$response->getStatusCode()} returned.", $response->getStatusCode()); } public function getResponse() { return $this->response; } }
}
namespace Symfony\Contracts\HttpClient {
interface HttpClientInterface {}
interface ResponseInterface {}
}
namespace Symfony\Component\HttpClient\Response {
class MockResponse implements \Symfony\Contracts\HttpClient\ResponseInterface
{
    private string $body;
    private int $status;
    private bool $isRead = false;
    public function __construct(string|iterable $body = '', array $info = []) { [$this->body, $this->status] = [$body, $info['http_code'] ?? 200]; }
    public function getStatusCode(): int { return $this->status; }
    private function check(bool $throw): void { if ($throw && $this->status >= 400) { throw $this->status >= 500 ? new \Symfony\Component\HttpClient\Exception\ServerException($this) : new \Symfony\Component\HttpClient\Exception\ClientException($this); } }
    public function getContent(bool $throw = true): string { $this->check($throw); return $this->body; }
    public function toArray(bool $throw = true): array { $this->check($throw); return json_decode($this->body, true, 512, JSON_THROW_ON_ERROR); }
    public function getHeaders(bool $throw = true): array { $this->check($throw); return []; }
}
class JsonMockResponse extends MockResponse { public function __construct(mixed $body = [], array $info = []) { parent::__construct(json_encode($body), $info); } }
}
namespace Symfony\Component\HttpClient {
/** For scenarios: #[Bind(HttpClientInterface::class, ...)] or boot() gives it with the answers. */
class MockHttpClient implements \Symfony\Contracts\HttpClient\HttpClientInterface
{
    private $factory;
    public function __construct($responseFactory = null, ?string $baseUri = 'https://example.com') { $this->factory = $responseFactory; }
    public function request(string $method, string $url, array $options = []): \Symfony\Contracts\HttpClient\ResponseInterface
    {
        return \TlaPhp\Php\Model::ask_("{$method} {$url}", fn () => $this->answer_($method, $url, $options), fn (bool $isDone) => new Exception\TransportException($isDone ? "Idle timeout reached for \"{$url}\"." : "Couldn't connect to server for \"{$url}\"."));
    }
    private function answer_(string $method, string $url, array $options): \Symfony\Contracts\HttpClient\ResponseInterface
    {
        $factory = $this->factory;
        return $factory instanceof \Closure ? $factory($method, $url, $options) : (is_array($factory) ? (array_shift($this->factory) ?? throw new Exception\TransportException('The response factory iterator passed to MockHttpClient is empty.')) : ($factory ?? new Response\MockResponse()));
    }
    public function withOptions(array $options): static { return $this; }
}
}

namespace Symfony\Component\Mime {
class RawMessage {}
class Address { public function __construct(string $address, string $name = '') {} }
class Email extends RawMessage { public function __call(string $method, array $arguments): static { return $this; } }
}
namespace Symfony\Bridge\Twig\Mime { class TemplatedEmail extends \Symfony\Component\Mime\Email {} }
namespace Symfony\Component\Mailer {
interface MailerInterface { const MODELLED_BY = Mailer::class; }
class Mailer implements MailerInterface { public function send($message, $envelope = null): void { \TlaPhp\Php\Model::ask_('send mail', fn () => \TlaPhp\op('record', 'mail', $message::class), fn () => new \Symfony\Component\Mailer\Exception\TransportException('The mail server did not answer')); } }
}
namespace Symfony\Component\Mailer\Exception {
interface ExceptionInterface extends \Throwable {}
interface TransportExceptionInterface extends ExceptionInterface {}
class TransportException extends \RuntimeException implements TransportExceptionInterface {}
}

namespace Symfony\Component\Validator {
interface ConstraintViolationInterface { public function getMessage(): string|\Stringable; public function getPropertyPath(): string; public function getInvalidValue(): mixed; }
interface ConstraintViolationListInterface extends \Traversable, \Countable, \ArrayAccess {}
class ConstraintViolation implements ConstraintViolationInterface
{
    public function __construct(private string|\Stringable $message, private ?string $template, private array $parameters, private mixed $root, private ?string $path, private mixed $value, private ?int $plural = null, private ?string $code = null) {}
    public function getMessage(): string|\Stringable { return $this->message; }
    public function getRoot(): mixed { return $this->root; }
    public function getPropertyPath(): string { return $this->path ?? ''; }
    public function getInvalidValue(): mixed { return $this->value; }
    public function getCode(): ?string { return $this->code; }
}
class ConstraintViolationList implements \IteratorAggregate, ConstraintViolationListInterface
{
    private array $violations = [];
    public function __construct(iterable $violations = []) { foreach ($violations as $violation) { $this->violations[] = $violation; } }
    public function __toString(): string { return implode("\n", array_map(fn ($one) => $one->getPropertyPath() . ': ' . $one->getMessage(), $this->violations)); }
    public function add(ConstraintViolationInterface $violation): void { $this->violations[] = $violation; }
    public function addAll(self $other): void { foreach ($other as $violation) { $this->violations[] = $violation; } }
    public function get(int $offset): ConstraintViolationInterface { return $this->violations[$offset] ?? throw new \OutOfBoundsException(sprintf('The offset "%s" does not exist.', $offset)); }
    public function has(int $offset): bool { return isset($this->violations[$offset]); }
    public function getIterator(): \ArrayIterator { return new \ArrayIterator($this->violations); }
    public function count(): int { return count($this->violations); }
    public function offsetExists(mixed $offset): bool { return $this->has($offset); }
    public function offsetGet(mixed $offset): ConstraintViolationInterface { return $this->get($offset); }
    public function offsetSet(mixed $offset, mixed $violation): void { $offset === null ? $this->violations[] = $violation : $this->violations[$offset] = $violation; }
    public function offsetUnset(mixed $offset): void { unset($this->violations[$offset]); }
}
}
namespace Symfony\Component\Validator\Validator {
interface ValidatorInterface { const MODELLED_BY = ModelledValidator::class; public function validate(mixed $value, $constraints = null, $groups = null): \Symfony\Component\Validator\ConstraintViolationListInterface; }
/** It reads no constraints: a scenario is about requests that got through. */
class ModelledValidator implements ValidatorInterface
{
    const IS_SHARED = true;
    public function validate(mixed $value, $constraints = null, $groups = null): \Symfony\Component\Validator\ConstraintViolationListInterface
    {
        \TlaPhp\note('The validator of Symfony reads no constraints here, and finds nothing wrong: give valid data, or bind a validator of your own with #[Bind(ValidatorInterface::class, ...)]');
        return new \Symfony\Component\Validator\ConstraintViolationList();
    }
}
}
namespace ApiPlatform\Validator {
interface ValidatorInterface { const MODELLED_BY = ModelledValidator::class; public function validate(object $data, array $context = []): void; }
class ModelledValidator implements ValidatorInterface { public function __construct(private \Symfony\Component\Validator\Validator\ValidatorInterface $validator) {} public function validate(object $data, array $context = []): void { $this->validator->validate($data); } }
}
namespace Symfony\Component\Serializer { interface SerializerInterface {} }
namespace Symfony\Component\Serializer\Normalizer { interface NormalizerInterface {} }

namespace Symfony\Component\Console\Exception {
class RuntimeException extends \RuntimeException {}
class LogicException extends \LogicException {}
class InvalidArgumentException extends \InvalidArgumentException {}
class InvalidOptionException extends InvalidArgumentException {}
}
namespace Symfony\Component\Console\Attribute {
class Argument { public function __construct(public string $description = '', public string $name = '', public array|\Closure $suggestedValues = []) {} }
class Option { public function __construct(public string $description = '', public string $name = '', public $shortcut = null, public array|\Closure $suggestedValues = []) {} }
}
namespace Symfony\Component\Console\Command {
/** A command that a process runs: `$command->run(new ArrayInput(['id' => 1, '--force' => true]), new NullOutput())`. What it prints is left out. */
class Command
{
    const SUCCESS = 0;
    const FAILURE = 1;
    const INVALID = 2;
    private ?string $name_;
    private \Symfony\Component\Console\Input\InputDefinition $definition_;
    private $code_ = null;
    public function __construct(?string $name = null) { $this->name_ = $name; $this->definition_ = new \Symfony\Component\Console\Input\InputDefinition(); $this->configure(); }
    protected function configure() {}
    protected function initialize(\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Output\OutputInterface $output) {}
    protected function interact(\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Output\OutputInterface $output) {}
    protected function execute(\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Output\OutputInterface $output) { throw new \Symfony\Component\Console\Exception\LogicException('You must override the execute() method in the concrete command class.'); }
    public function setName(string $name): static { $this->name_ = $name; return $this; }
    public function getName(): ?string { return $this->name_; }
    public function setDescription(string $description): static { return $this; }
    public function setHelp(string $help): static { return $this; }
    public function setHidden(bool $hidden = true): static { return $this; }
    public function setAliases(iterable $aliases): static { return $this; }
    public function addUsage(string $usage): static { return $this; }
    public function setCode(callable $code): static { $this->code_ = $code; return $this; }
    public function setDefinition(array|\Symfony\Component\Console\Input\InputDefinition $definition): static { $this->definition_ = is_array($definition) ? new \Symfony\Component\Console\Input\InputDefinition($definition) : $definition; return $this; }
    public function getDefinition(): \Symfony\Component\Console\Input\InputDefinition { return $this->definition_; }
    public function addArgument(string $name, ?int $mode = null, string $description = '', mixed $default = null, array|\Closure $suggestedValues = []): static { $this->definition_->addArgument(new \Symfony\Component\Console\Input\InputArgument($name, $mode, $description, $default)); return $this; }
    public function addOption(string $name, string|array|null $shortcut = null, ?int $mode = null, string $description = '', mixed $default = null, array|\Closure $suggestedValues = []): static { $this->definition_->addOption(new \Symfony\Component\Console\Input\InputOption($name, $shortcut, $mode, $description, $default)); return $this; }
    public function run(\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Output\OutputInterface $output): int
    {
        $isCallable = $this->code_ === null && method_exists($this, '__invoke');
        if ($isCallable) {
            \Symfony\Component\Console\ModelledArguments::define($this, $this->definition_);
        }
        $input->bind($this->definition_);
        $this->initialize($input, $output);
        if ($input->isInteractive()) {
            $this->interact($input, $output);
        }
        $input->validate();
        if ($isCallable) {
            return $this->__invoke(...\Symfony\Component\Console\ModelledArguments::read($this, $input, $output)) ?? 0;
        }
        return $this->code_ !== null ? (($this->code_)($input, $output) ?? 0) : $this->execute($input, $output);
    }
}
}
namespace Symfony\Component\Console {
/** The parameters of an `__invoke()` with #[Argument] and #[Option]. */
class ModelledArguments
{
    public static function define(object $command, Input\InputDefinition $definition): void
    {
        foreach (\TlaPhp\param_types($command, '__invoke') as $one) {
            foreach ($one['attributes'] ?? [] as [$attribute, $arguments]) {
                $name = $arguments['name'] ?? $arguments[1] ?? '';
                if ($attribute === Attribute\Argument::class && !$definition->hasArgument($name ?: $one['name'])) {
                    $definition->addArgument(new Input\InputArgument($name ?: self::kebab($one['name']), ($one['hasDefault'] || $one['isNullable'] ? 2 : 1) | ($one['type'] === 'array' ? 4 : 0)));
                } elseif ($attribute === Attribute\Option::class && !$definition->hasOption($name ?: $one['name'])) {
                    $definition->addOption(new Input\InputOption($name ?: self::kebab($one['name']), null, $one['type'] === 'bool' ? 1 : ($one['type'] === 'array' ? 10 : 2)));
                }
            }
        }
    }
    /** `Symfony\Component\String\u($name)->kebab()` of a parameter. */
    private static function kebab(string $name): string { return strtolower(preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '-', $name)); }
    public static function read(object $command, Input\InputInterface $input, Output\OutputInterface $output): array
    {
        $given = [];
        foreach (\TlaPhp\param_types($command, '__invoke') as $one) {
            $type = $one['class'] ?? $one['type'];
            $value = null;
            $isFound = false;
            foreach ($one['attributes'] ?? [] as [$attribute, $arguments]) {
                $name = $arguments['name'] ?? $arguments[1] ?? '' ?: self::kebab($one['name']);
                if ($attribute === Attribute\Argument::class || $attribute === Attribute\Option::class) {
                    $value = $attribute === Attribute\Argument::class ? $input->getArgument($name) : $input->getOption($name);
                    $isFound = true;
                }
            }
            if ($isFound && $one['hasDefault'] && ($value === null || $value === false || $value === [])) {
                continue;
            }
            if (!$isFound) {
                $value = match (true) {
                    $type !== null && is_a(Style\SymfonyStyle::class, $type, true) => new Style\SymfonyStyle($input, $output),
                    $type === Input\InputInterface::class => $input,
                    $type === Output\OutputInterface::class => $output,
                    default => \TlaPhp\unsupported("The parameter \${$one['name']} of " . $command::class . '::__invoke() is not modelled: use #[Argument], #[Option], InputInterface, OutputInterface or SymfonyStyle'),
                };
            } elseif ($value !== null) {
                $value = match (true) {
                    $type === 'int' => (int) $value,
                    $type === 'float' => (float) $value,
                    $type === 'bool' => (bool) $value,
                    $type === 'string' => (string) $value,
                    is_string($type) && enum_exists($type) && !$value instanceof $type => $type::tryFrom($value) ?? throw new Exception\InvalidArgumentException("The value \"{$value}\" is not valid for the \"{$one['name']}\" argument."),
                    default => $value,
                };
            } elseif ($type === 'bool' && !$one['isNullable']) {
                $value = false;
            }
            $given[$one['name']] = $value;
        }
        return $given;
    }
}
}
namespace Symfony\Component\Console\Input {
interface InputInterface { const MODELLED_BY = ArrayInput::class; }
class InputArgument
{
    const REQUIRED = 1; const OPTIONAL = 2; const IS_ARRAY = 4;
    private int $mode;
    public function __construct(private string $name, ?int $mode = null, string $description = '', private mixed $default = null, array|\Closure $suggestedValues = []) { $this->mode = $mode ?? 2; }
    public function getName(): string { return $this->name; }
    public function isRequired(): bool { return ($this->mode & 1) === 1; }
    public function isArray(): bool { return ($this->mode & 4) === 4; }
    public function getDefault(): mixed { return $this->isArray() ? $this->default ?? [] : $this->default; }
}
class InputOption
{
    const VALUE_NONE = 1; const VALUE_REQUIRED = 2; const VALUE_OPTIONAL = 4; const VALUE_IS_ARRAY = 8; const VALUE_NEGATABLE = 16;
    private int $mode;
    private string $name;
    private array $shortcuts;
    public function __construct(string $name, string|array|null $shortcut = null, ?int $mode = null, string $description = '', private mixed $default = null, array|\Closure $suggestedValues = [])
    {
        $this->name = str_starts_with($name, '--') ? substr($name, 2) : $name;
        $this->mode = $mode ?? 1;
        $this->shortcuts = is_array($shortcut) ? $shortcut : ($shortcut === null ? [] : explode('|', str_replace('-', '', $shortcut)));
    }
    public function getName(): string { return $this->name; }
    public function hasShortcut_(string $shortcut): bool { return in_array($shortcut, $this->shortcuts, true); }
    public function acceptValue(): bool { return ($this->mode & 6) !== 0; }
    public function isValueRequired(): bool { return ($this->mode & 2) === 2; }
    public function isArray(): bool { return ($this->mode & 8) === 8; }
    public function isNegatable(): bool { return ($this->mode & 16) === 16; }
    public function getDefault(): mixed { return $this->isArray() ? $this->default ?? [] : ($this->acceptValue() || $this->isNegatable() ? $this->default : false); }
}
class InputDefinition
{
    private array $arguments = [];
    private array $options = [];
    public function __construct(array $definition = []) { foreach ($definition as $one) { $one instanceof InputOption ? $this->addOption($one) : $this->addArgument($one); } }
    public function addArgument(InputArgument $argument): void { $this->arguments[$argument->getName()] = $argument; }
    public function addOption(InputOption $option): void { $this->options[$option->getName()] = $option; }
    public function hasArgument(string|int $name): bool { return isset($this->arguments[$name]); }
    public function hasOption(string $name): bool { return isset($this->options[$name]); }
    public function getArguments(): array { return $this->arguments; }
    public function getOptions(): array { return $this->options; }
}
class ArrayInput implements InputInterface
{
    private array $given_;
    private array $arguments_ = [];
    private array $options_ = [];
    private ?InputDefinition $definition_ = null;
    private bool $isInteractive_ = false;
    public function __construct(array $parameters = [], ?InputDefinition $definition = null)
    {
        $this->given_ = $parameters;
        if ($definition !== null) {
            $this->bind($definition);
        }
    }
    public function bind(InputDefinition $definition): void
    {
        $this->definition_ = $definition;
        [$this->arguments_, $this->options_] = [[], []];
        foreach ($this->given_ as $key => $value) {
            if (!str_starts_with((string) $key, '-')) {
                if (!$definition->hasArgument($key) && $key !== 'command') {
                    throw new \Symfony\Component\Console\Exception\InvalidArgumentException(sprintf('The "%s" argument does not exist.', $key));
                }
                $this->arguments_[$key] = $value;
                continue;
            }
            $name = ltrim($key, '-');
            if (!str_starts_with($key, '--')) {
                foreach ($definition->getOptions() as $option) {
                    $name = $option->hasShortcut_($name) ? $option->getName() : $name;
                }
            }
            if (str_starts_with($name, 'no-') && !$definition->hasOption($name) && $definition->hasOption(substr($name, 3)) && $definition->getOptions()[substr($name, 3)]->isNegatable()) {
                $this->options_[substr($name, 3)] = false;
                continue;
            }
            $option = $definition->getOptions()[$name] ?? throw new \Symfony\Component\Console\Exception\InvalidOptionException(sprintf('The "--%s" option does not exist.', $name));
            if ($value === null && $option->isValueRequired()) {
                throw new \Symfony\Component\Console\Exception\InvalidOptionException(sprintf('The "--%s" option requires a value.', $name));
            }
            $this->options_[$name] = $value ?? ($option->acceptValue() ? null : true);
        }
    }
    public function validate(): void
    {
        $missing = [];
        foreach ($this->definition_?->getArguments() ?? [] as $name => $argument) {
            if ($argument->isRequired() && !array_key_exists($name, $this->arguments_)) {
                $missing[] = $name;
            }
        }
        if ($missing !== []) {
            throw new \Symfony\Component\Console\Exception\RuntimeException(sprintf('Not enough arguments (missing: "%s").', implode(', ', $missing)));
        }
    }
    public function isInteractive(): bool { return $this->isInteractive_; }
    public function setInteractive(bool $interactive): void { $this->isInteractive_ = $interactive; }
    public function hasArgument(string $name): bool { return $this->definition_?->hasArgument($name) ?? array_key_exists($name, $this->given_); }
    public function hasOption(string $name): bool { return $this->definition_?->hasOption($name) ?? array_key_exists("--{$name}", $this->given_); }
    public function getArguments(): array { return array_replace(array_map(fn ($one) => $one->getDefault(), $this->definition_?->getArguments() ?? []), $this->arguments_); }
    public function getOptions(): array { return array_replace(array_map(fn ($one) => $one->getDefault(), $this->definition_?->getOptions() ?? []), $this->options_); }
    /** Without a definition, as when a scenario calls execute() itself, it is what was given. */
    public function getArgument(string $name): mixed
    {
        if ($this->definition_ === null) {
            return $this->given_[$name] ?? null;
        }
        return $this->hasArgument($name) ? $this->getArguments()[$name] : throw new \Symfony\Component\Console\Exception\InvalidArgumentException(sprintf('The "%s" argument does not exist.', $name));
    }
    public function getOption(string $name): mixed
    {
        if ($this->definition_ === null) {
            return $this->given_["--{$name}"] ?? null;
        }
        return $this->hasOption($name) ? $this->getOptions()[$name] : throw new \Symfony\Component\Console\Exception\InvalidArgumentException(sprintf('The "%s" option does not exist.', $name));
    }
    public function setArgument(string $name, mixed $value): void { $this->arguments_[$name] = $value; }
    public function setOption(string $name, mixed $value): void { $this->options_[$name] = $value; }
    public function hasParameterOption(string|array $values, bool $onlyParams = false): bool { foreach ((array) $values as $one) { if (array_key_exists($one, $this->given_)) { return true; } } return false; }
}
}
namespace Symfony\Component\Console\Output {
interface OutputInterface
{
    const MODELLED_BY = NullOutput::class;
    const VERBOSITY_SILENT = 8; const VERBOSITY_QUIET = 16; const VERBOSITY_NORMAL = 32; const VERBOSITY_VERBOSE = 64; const VERBOSITY_VERY_VERBOSE = 128; const VERBOSITY_DEBUG = 256;
    const OUTPUT_NORMAL = 1; const OUTPUT_RAW = 2; const OUTPUT_PLAIN = 4;
}
interface ConsoleOutputInterface extends OutputInterface { const MODELLED_BY = NullOutput::class; }
abstract class Output implements OutputInterface
{
    public function write(string|iterable $messages, bool $newline = false, int $options = 0): void {}
    public function writeln(string|iterable $messages, int $options = 0): void {}
    public function setVerbosity(int $level): void {}
    public function getVerbosity(): int { return self::VERBOSITY_NORMAL; }
    public function isSilent(): bool { return false; }
    public function isQuiet(): bool { return false; }
    public function isVerbose(): bool { return false; }
    public function isVeryVerbose(): bool { return false; }
    public function isDebug(): bool { return false; }
    public function setDecorated(bool $decorated): void {}
    public function isDecorated(): bool { return false; }
}
class NullOutput extends Output implements ConsoleOutputInterface { public function section() { return $this; } public function getErrorOutput() { return $this; } }
class ConsoleOutput extends NullOutput {}
class BufferedOutput extends Output
{
    private string $text_ = '';
    public function write(string|iterable $messages, bool $newline = false, int $options = 0): void { foreach (is_iterable($messages) ? $messages : [$messages] as $one) { $this->text_ .= $one . ($newline ? "\n" : ''); } }
    public function writeln(string|iterable $messages, int $options = 0): void { $this->write($messages, true); }
    public function fetch(): string { [$text, $this->text_] = [$this->text_, '']; return $text; }
}
}
namespace Symfony\Component\Console\Helper {
class ProgressBar
{
    private int $step_ = 0;
    public function __construct($output = null, private int $max_ = 0, float $minSecondsBetweenRedraws = 0.04) {}
    public function start(?int $max = null, int $startAt = 0): void { $this->max_ = $max ?? $this->max_; $this->step_ = $startAt; }
    public function advance(int $step = 1): void { $this->step_ += $step; }
    public function setProgress(int $step): void { $this->step_ = $step; }
    public function getProgress(): int { return $this->step_; }
    public function getMaxSteps(): int { return $this->max_; }
    public function setMaxSteps(int $max): void { $this->max_ = $max; }
    public function finish(): void {}
    public function display(): void {}
    public function clear(): void {}
    public function setFormat(string $format): void {}
    public function setMessage(string $message, string $name = 'message'): void {}
    public function setRedrawFrequency(?int $freq): void {}
    public function iterate(iterable $iterable, ?int $max = null): iterable { return $iterable; }
}
class Table
{
    public function __construct($output = null) {}
    public function setHeaders(array $headers): static { return $this; }
    public function setRows(array $rows): static { return $this; }
    public function addRow($row): static { return $this; }
    public function addRows(array $rows): static { return $this; }
    public function setStyle($name): static { return $this; }
    public function render(): void {}
}
}
namespace Symfony\Component\Console\Style {
interface StyleInterface {}
/** What it prints is left out, and a question gets its default answer, as with `--no-interaction`. */
class SymfonyStyle extends \Symfony\Component\Console\Output\Output implements StyleInterface
{
    public function __construct($input, $output) {}
    public function block(string|array $messages, ?string $type = null, ?string $style = null, string $prefix = ' ', bool $padding = false, bool $escape = true): void {}
    public function title(string $message): void {}
    public function section(string $message): void {}
    public function listing(array $elements): void {}
    public function text(string|array $message): void {}
    public function comment(string|array $message): void {}
    public function success(string|array $message): void {}
    public function error(string|array $message): void {}
    public function warning(string|array $message): void {}
    public function note(string|array $message): void {}
    public function info(string|array $message): void {}
    public function caution(string|array $message): void {}
    public function table(array $headers, array $rows): void {}
    public function horizontalTable(array $headers, array $rows): void {}
    public function definitionList(...$list): void {}
    public function ask(string $question, ?string $default = null, ?callable $validator = null): mixed { return $validator === null ? $default : $validator($default); }
    public function confirm(string $question, bool $default = true): bool { return $default; }
    public function choice(string $question, array $choices, mixed $default = null, bool $multiSelect = false): mixed { return $default; }
    public function progressStart(int $max = 0): void {}
    public function progressAdvance(int $step = 1): void {}
    public function progressFinish(): void {}
    public function createProgressBar(int $max = 0): \Symfony\Component\Console\Helper\ProgressBar { return new \Symfony\Component\Console\Helper\ProgressBar(null, $max); }
    public function progressIterate(iterable $iterable, ?int $max = null): iterable { return $iterable; }
    public function newLine(int $count = 1): void {}
    public function createTable(): \Symfony\Component\Console\Helper\Table { return new \Symfony\Component\Console\Helper\Table(); }
    public function getErrorStyle(): self { return $this; }
}
}

namespace Symfony\Component\DependencyInjection\ParameterBag {
interface ContainerBagInterface { const MODELLED_BY = ModelledParameters::class; }
interface ParameterBagInterface { const MODELLED_BY = ModelledParameters::class; }
class ModelledParameters implements ParameterBagInterface, ContainerBagInterface
{
    const IS_SHARED = true;
    public function get(string $name): mixed { return \Symfony\Component\DependencyInjection\ModelledServices::value("%{$name}%"); }
    public function has(string $name): bool { return \Symfony\Component\DependencyInjection\ModelledServices::hasParameter($name); }
}
}

namespace Symfony\Component\DependencyInjection {
/** What config/services.yaml says of the services of the application. */
class ModelledServices
{
    private static ?array $config = null;
    /** What #[AutowireDecorated] gives to the decorator that is being built. */
    private static ?object $inner = null;

    private static ?array $registered = null;
    /** @var array<string, array<string, string>> the services of `Type $name` aliases, by name and type */
    private static array $named = [];

    private static function config(): array { return self::$config ??= \TlaPhp\yaml('config/services.yaml') ?? []; }

    /** A path of services.yaml, from the root of the project. */
    private static function path(string $relative): string
    {
        $parts = ['config'];
        foreach (explode('/', $relative) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }
        return implode('/', $parts);
    }
    /** `a/{b,c}` as `a/b` and `a/c`. */
    private static function expand(string $pattern): array
    {
        if (preg_match('/^(.*)\{([^{}]*)\}(.*)$/', $pattern, $match) !== 1) {
            return [$pattern];
        }
        $all = [];
        foreach (explode(',', $match[2]) as $alternative) {
            $all = [...$all, ...self::expand($match[1] . $alternative . $match[3])];
        }
        return $all;
    }
    /** The classes of the directories and files that a `resource` or `exclude` names. */
    private static function classesOf(string|array $patterns): array
    {
        $classes = [];
        foreach ((array) $patterns as $pattern) {
            foreach (self::expand((string) $pattern) as $one) {
                $one = rtrim(self::path($one), '/');
                if (str_ends_with($one, '/*')) {
                    $one = substr($one, 0, -2);
                }
                if (preg_match('/[*?\[]/', $one) === 1) {
                    \TlaPhp\unsupported("The pattern {$pattern} of config/services.yaml is not modelled: name directories, or use braces");
                }
                if (str_ends_with($one, '.php')) {
                    foreach (\TlaPhp\classes_in(dirname($one)) as $class) {
                        if (substr($class, (int) strrpos($class, '\\') + 1) === basename($one, '.php')) {
                            $classes[] = $class;
                        }
                    }
                } else {
                    $classes = [...$classes, ...\TlaPhp\classes_in($one)];
                }
            }
        }
        return $classes;
    }
    private static function tagsOf(mixed $tags): array
    {
        $found = [];
        foreach ((array) $tags as $tag) {
            $found[] = is_string($tag) ? ['name' => $tag] : $tag;
        }
        return $found;
    }

    /**
     * The classes that services.yaml makes services, in order, with whether the attributes and interfaces of the application configure them
     * (`autoconfigure`) and their tags. Without the file: what a new application has. The classes of the scenario file count too.
     *
     * @return array<string, array{autoconfigure: bool, tags: list<array<string, mixed>>}>
     */
    public static function registered(): array
    {
        if (self::$registered !== null) {
            return self::$registered;
        }
        if (self::config() === []) {
            \TlaPhp\note('There is no config/services.yaml: the services of a new application are assumed, everything in src/ but DependencyInjection/, Entity/ and Kernel.php, with autoconfiguration.');
            $services = ['_defaults' => ['autoconfigure' => true], 'App\\' => ['resource' => '../src/', 'exclude' => ['../src/DependencyInjection/', '../src/Entity/', '../src/Kernel.php']]];
        } else {
            $services = self::config()['services'] ?? [];
        }
        $defaults = $services['_defaults'] ?? [];
        $found = [];
        foreach ($services as $id => $service) {
            if ($id === '_defaults' || $id === '_instanceof' || !is_array($service) && $service !== null || str_contains($id, ' $') || is_array($service) && isset($service['alias'])) {
                continue;
            }
            $autoconfigure = (bool) ($service['autoconfigure'] ?? $defaults['autoconfigure'] ?? false);
            if (str_ends_with($id, '\\') && isset($service['resource'])) {
                $excluded = isset($service['exclude']) ? self::classesOf($service['exclude']) : [];
                foreach (self::classesOf($service['resource']) as $class) {
                    if (str_starts_with($class, $id) && !in_array($class, $excluded, true)) {
                        $found[$class] = ['autoconfigure' => $autoconfigure, 'tags' => self::tagsOf($service['tags'] ?? [])];
                    }
                }
            } else {
                $class = $service['class'] ?? $id;
                $found[$class] = ['autoconfigure' => $autoconfigure, 'tags' => self::tagsOf($service['tags'] ?? [])];
            }
        }
        foreach ($services['_instanceof'] ?? [] as $type => $given) {
            if (array_diff(array_keys($given ?? []), ['tags', 'lazy', 'public', 'autowire', 'autoconfigure']) !== []) {
                \TlaPhp\unsupported("config/services.yaml sets `" . implode('`, `', array_diff(array_keys($given), ['tags', 'lazy', 'public', 'autowire', 'autoconfigure'])) . "` under _instanceof {$type}, which is not modelled");
            }
            foreach ($found as $class => $service) {
                if (class_exists($class) && (is_subclass_of($class, ltrim($type, '\\')) || $class === ltrim($type, '\\'))) {
                    $found[$class]['tags'] = [...$service['tags'], ...self::tagsOf($given['tags'] ?? [])];
                }
            }
        }
        foreach (\TlaPhp\classes_in('') as $class) {
            $found[$class] ??= ['autoconfigure' => true, 'tags' => []];
        }
        return self::$registered = $found;
    }
    public static function hasParameter(string $name): bool { return array_key_exists($name, self::config()['parameters'] ?? []); }

    /** The limiter runs its own code, from vendor/, on the cache of the application. */
    private static function limiter(string $name, array $config): object
    {
        if (!class_exists(\Symfony\Component\RateLimiter\RateLimiterFactory::class)) {
            \TlaPhp\unsupported("The rate limiter {$name} needs vendor/symfony/rate-limiter: run composer install, or say what to use with #[Bind] on the scenario");
        }
        if (isset($config['storage_service']) || isset($config['limiters'])) {
            \TlaPhp\unsupported("The rate limiter {$name} has a storage of its own, or is made of others, which is not modelled");
        }
        $container = \TlaPhp\Php\Container::get();
        $lock = array_key_exists('lock_factory', $config) ? $config['lock_factory'] : 'auto';
        $hasLock = $lock !== null && ($lock !== 'auto' || \TlaPhp\file_has('config/packages/lock.yaml', '/\S/'));
        $pool = $container->make(\Psr\Cache\CacheItemPoolInterface::class);
        $config = array_diff_key($config, ['lock_factory' => 1, 'cache_pool' => 1]);
        return new \Symfony\Component\RateLimiter\RateLimiterFactory(['id' => $name] + $config, new \Symfony\Component\RateLimiter\Storage\CacheStorage($pool), $hasLock ? $container->make(\Symfony\Component\Lock\LockFactory::class) : null);
    }

    public static function start(\TlaPhp\Php\Container $container): void
    {
        $services = self::config()['services'] ?? [];
        $decorators = [];
        foreach (\TlaPhp\classes_with('Symfony\\Component\\DependencyInjection\\Attribute\\AsDecorator') as $class) {
            foreach (\TlaPhp\attributes($class) as [$name, $arguments]) {
                $decorated = $arguments['decorates'] ?? $arguments[0] ?? '';
                // What the scenario binds is not decorated: it says what to use.
                if ($name === 'Symfony\\Component\\DependencyInjection\\Attribute\\AsDecorator' && !$container->isGiven($decorated)) {
                    $decorators[$arguments['priority'] ?? $arguments[1] ?? 0][] = [$decorated, $class];
                }
            }
        }
        foreach (['config/packages/rate_limiter.yaml', 'config/packages/framework.yaml'] as $file) {
            foreach (\TlaPhp\yaml($file)['framework']['rate_limiter'] ?? [] as $name => $limiter) {
                // `RateLimiterFactory $loginLimiter`, #[Target('login.limiter')] and #[Target('login')]
                $camel = lcfirst(str_replace(' ', '', ucwords((string) preg_replace('/[^a-zA-Z0-9]+/', ' ', "{$name}.limiter"))));
                foreach (['$' . $camel, '$' . $name . '.limiter', "limiter.{$name}"] as $id) {
                    self::bind($container, $id, fn () => self::limiter($name, $limiter));
                }
            }
        }
        foreach ($services['_defaults']['bind'] ?? [] as $wanted => $value) {
            // `Type $name` is known by its name.
            self::bind($container, preg_match('/\\$\\w+$/', $wanted, $match) === 1 ? $match[0] : $wanted, fn () => self::value($value));
        }
        foreach ($services as $id => $service) {
            if ($id === '_defaults' || $id === '_instanceof' || str_ends_with($id, '\\') || $service === null || (is_array($service) && isset($service['resource']))) {
                continue;
            }
            $alias = is_string($service) ? substr($service, 1) : ($service['alias'] ?? null);
            if ($alias !== null) {
                $alias = ltrim($alias, '@?');
                if (preg_match('/^(\S+) \$(\w+)$/', $id, $named) === 1) {
                    // `Type $name`: autowired for a parameter of that name; the type is not looked at
                    self::$named[$named[2]][ltrim($named[1], '\\')] = $alias;
                    self::bind($container, '$' . $named[2], fn () => self::service($alias));
                    continue;
                }
                self::bind($container, $id, fn () => self::service($alias));
                continue;
            }
            $class = $service['class'] ?? $id;
            $unknown = array_diff(array_keys($service), ['class', 'arguments', 'bind', 'public', 'autowire', 'autoconfigure', 'tags', 'shared', 'lazy']);
            if (isset($service['decorates'])) {
                $id = $service['decorates'];
            }
            self::bind($container, $id, function () use ($id, $class, $service, $unknown, $container) {
                if ($unknown !== [] || ($service['shared'] ?? true) !== true) {
                    \TlaPhp\unsupported('config/services.yaml builds ' . $id . ' with `' . ($unknown === [] ? 'shared: false' : implode('`, `', $unknown)) . '`, which is not modelled: say what to use with #[Bind] on the scenario');
                }
                $arguments = [];
                foreach ([...($service['bind'] ?? []), ...($service['arguments'] ?? [])] as $name => $value) {
                    $arguments[is_string($name) ? ltrim(substr($name, strpos($name, '$') ?: 0), '$') : $name] = self::value($value);
                }
                return $container->make_($class, $arguments);
            });
        }
        // The one with the highest priority is the first around the service.
        krsort($decorators);
        foreach ($decorators as $group) {
            foreach ($group as [$decorated, $class]) {
                $container->decorate($decorated, function ($inner) use ($container, $decorated, $class) {
                    [$before, self::$inner] = [self::$inner, $inner];
                    $object = $container->make_($class, [$decorated => $inner, 'inner' => $inner]);
                    self::$inner = $before;
                    return $object;
                });
            }
        }
    }
    private static function bind(\TlaPhp\Php\Container $container, string $wanted, \Closure $make): void
    {
        if (!$container->isGiven($wanted)) {
            $container->bind($wanted, $make, true);
        }
    }

    public static function service(string $id): mixed
    {
        $container = \TlaPhp\Php\Container::get();
        if (!$container->isGiven($id) && !class_exists($id) && !interface_exists($id)) {
            \TlaPhp\unsupported("Nothing says what the service {$id} is: add #[Bind('{$id}', ...)] to the scenario");
        }
        return $container->make($id);
    }

    /** A value of the configuration: `@service`, `%parameter%`, `%env(NAME)%` or itself. */
    public static function value(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::value(...), $value);
        }
        if (!is_string($value)) {
            return $value;
        }
        if (str_starts_with($value, '!') || str_starts_with($value, '@=')) {
            \TlaPhp\unsupported("The value {$value} of config/services.yaml is not modelled");
        }
        if (str_starts_with($value, '@') && !str_starts_with($value, '@@')) {
            return self::service(ltrim($value, '@?'));
        }
        if (preg_match('/^%([^%]+)%$/', $value, $match) === 1) {
            return self::parameter($match[1]);
        }
        return str_replace('%%', '%', preg_replace_callback('/(?<!%)%([^%\\s]+)%/', fn ($match) => (string) self::parameter($match[1]), $value));
    }
    /** What is in `%env(...)%`: `int:default:some_parameter:NAME` reads from right to left. Null when nothing says what it is. */
    private static function environment(string $what): mixed
    {
        if (preg_match('/^(\w+):(.+)$/s', $what, $match) !== 1) {
            return \TlaPhp\dotenv($what) ?? self::config()['parameters']["env({$what})"] ?? null;
        }
        [, $processor, $rest] = $match;
        if ($processor === 'default') {
            [$fallback, $rest] = explode(':', $rest, 2);
            $value = self::environment($rest);
            return $value !== null && $value !== '' ? $value : ($fallback === '' ? null : self::parameter($fallback));
        }
        if ($processor === 'key' || $processor === 'enum') {
            [$wanted, $rest] = explode(':', $rest, 2);
        }
        $value = self::environment($rest);
        if ($value === null) {
            return null;
        }
        return match ($processor) {
            'string' => (string) $value,
            'int' => (int) $value,
            'float' => (float) $value,
            'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'not' => !filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'trim' => trim($value),
            'base64' => base64_decode(strtr($value, '-_', '+/')),
            'urlencode' => rawurlencode($value),
            'json' => json_decode($value, true),
            'csv' => $value === '' ? [] : str_getcsv($value, ',', '"', ''),
            'key' => $value[$wanted] ?? \TlaPhp\unsupported("%env({$what})% has no key {$wanted}"),
            'enum' => $wanted::tryFrom($value) ?? \TlaPhp\unsupported("%env({$what})%: {$wanted} has no case {$value}"),
            default => \TlaPhp\unsupported("%env({$processor}:...)% is not modelled: say what it is with #[Bind('%env({$what})%', ...)] on the scenario"),
        };
    }
    private static function parameter(string $name): mixed
    {
        $container = \TlaPhp\Php\Container::get();
        if ($container->isGiven("%{$name}%")) {
            return $container->make("%{$name}%");
        }
        if (preg_match('/^env\\((.+)\\)$/', $name, $match) === 1) {
            return self::environment($match[1]) ?? (preg_match('/(^|:)default:/', $match[1]) === 1 ? null : \TlaPhp\unsupported("Nothing says what " . substr($match[1], (int) strrpos(":{$match[1]}", ':')) . " is: put it in .env, or add #[Bind('%{$name}%', ...)] to the scenario"));
        }
        return match (true) {
            self::hasParameter($name) => self::value(self::config()['parameters'][$name]),
            $name === 'kernel.project_dir' => '/app',
            $name === 'kernel.environment' => 'prod',
            $name === 'kernel.debug' => false,
            default => \TlaPhp\unsupported("Nothing says what the parameter {$name} is: add #[Bind('%{$name}%', ...)] to the scenario"),
        };
    }

    /** What #[Autowire] on a parameter gives, or null when there is no such attribute. */
    public static function autowired(array $attributes, ?string $class = null): ?array
    {
        foreach ($attributes as [$name, $arguments]) {
            if ($name !== 'Symfony\\Component\\DependencyInjection\\Attribute\\Autowire') {
                if ($name === 'Symfony\\Component\\DependencyInjection\\Attribute\\Target') {
                    $target = $arguments['name'] ?? $arguments[0] ?? \TlaPhp\unsupported('#[Target] without a name takes the name of the parameter, which is not known here: give it, #[Target(\'name\')]');
                    if (!isset(self::$named[$target])) {
                        $container = \TlaPhp\Php\Container::get();
                        // The bundle of Monolog makes a logger for each channel; here they are all the same.
                        if ($container->isGiven('$' . $target) || $class === \Psr\Log\LoggerInterface::class || ($class !== null && $container->isGiven($class))) {
                            return [$container->make($container->isGiven('$' . $target) ? '$' . $target : $class)];
                        }
                    }
                    $aliases = self::$named[$target] ?? \TlaPhp\unsupported("#[Target('{$target}')] needs a named alias in config/services.yaml (`Type \${$target}: ...`), or #[Bind('\${$target}', ...)] on the scenario");
                    count($aliases) === 1 || \TlaPhp\unsupported("#[Target('{$target}')] with named aliases of several types is not modelled");
                    return [self::service(reset($aliases))];
                }
                if ($name === 'Symfony\\Component\\DependencyInjection\\Attribute\\AutowireDecorated') {
                    return [self::$inner];
                }
                continue;
            }
            $value = match (true) {
                isset($arguments['service']) || isset($arguments[1]) => '@' . ltrim($arguments['service'] ?? $arguments[1], '@'),
                isset($arguments['env']) || isset($arguments[3]) => '%env(' . ($arguments['env'] ?? $arguments[3]) . ')%',
                isset($arguments['param']) || isset($arguments[4]) => '%' . ($arguments['param'] ?? $arguments[4]) . '%',
                isset($arguments['value']) || isset($arguments[0]) => $arguments['value'] ?? $arguments[0],
                isset($arguments['lazy']) && count($arguments) === 1 => null,
                default => \TlaPhp\unsupported('#[Autowire] with these arguments is not modelled'),
            };
            return $value === null ? null : [self::value($value)];
        }
        return null;
    }

    /** The class that says it stands for an interface. */
    public static function aliased(string $interface, array $classes): ?string
    {
        foreach ($classes as $class) {
            foreach (\TlaPhp\attributes($class) as [$name, $arguments]) {
                if ($name === 'Symfony\\Component\\DependencyInjection\\Attribute\\AsAlias' && ($arguments['id'] ?? $arguments[0] ?? $interface) === $interface) {
                    return $class;
                }
            }
        }
        return null;
    }
}
}

namespace Symfony\Component\Security\Core\Authentication\Token {
interface TokenInterface {}
abstract class AbstractToken implements TokenInterface
{
    protected $user_ = null;
    protected array $roles_ = [];
    private array $attributes_ = [];
    public function __construct(array $roles = []) { $this->roles_ = $roles; }
    public function getUser(): ?\Symfony\Component\Security\Core\User\UserInterface { return $this->user_; }
    public function setUser($user): void { $this->user_ = $user; }
    public function getRoleNames(): array { return $this->roles_; }
    public function getUserIdentifier(): string { return $this->user_ === null ? '' : $this->user_->getUserIdentifier(); }
    public function getAttributes(): array { return $this->attributes_; }
    public function hasAttribute(string $name): bool { return array_key_exists($name, $this->attributes_); }
    public function getAttribute(string $name): mixed { return $this->attributes_[$name] ?? throw new \InvalidArgumentException(sprintf('This token has no "%s" attribute.', $name)); }
    public function setAttribute(string $name, mixed $value): void { $this->attributes_[$name] = $value; }
}
class NullToken extends AbstractToken { public function __construct() {} }
class UsernamePasswordToken extends AbstractToken
{
    private string $firewall_;
    public function __construct(\Symfony\Component\Security\Core\User\UserInterface $user, string $firewallName = 'main', array $roles = []) { parent::__construct($roles); $this->user_ = $user; $this->firewall_ = $firewallName; }
    public function getFirewallName(): string { return $this->firewall_; }
}
}
namespace Symfony\Component\Security\Core\Authentication\Token\Storage {
interface TokenStorageInterface { const MODELLED_BY = TokenStorage::class; }
class TokenStorage implements TokenStorageInterface
{
    const IS_SHARED = true;
    private $token = null;
    public function getToken() { return $this->token; }
    public function setToken($token = null): void { $this->token = $token; }
}
}
namespace Symfony\Component\Security\Core\Role {
interface RoleHierarchyInterface { const MODELLED_BY = RoleHierarchy::class; }
class RoleHierarchy implements RoleHierarchyInterface
{
    const IS_SHARED = true;
    private array $under_;
    public function __construct() { $this->under_ = \Symfony\Bundle\SecurityBundle\ModelledSecurity::config()['role_hierarchy'] ?? []; }
    /** @return list<string> the roles, and those that they have under them */
    public function getReachableRoleNames(array $roles): array
    {
        $all = [];
        while ($roles !== []) {
            $role = array_shift($roles);
            if (!in_array($role, $all, true)) {
                $all[] = $role;
                $roles = [...$roles, ...(array) ($this->under_[$role] ?? [])];
            }
        }
        return $all;
    }
}
}
namespace Symfony\Component\Security\Core\Authorization\Voter {
class Vote { public int $result = 0; public array $extraData = []; public array $reasons = []; public string $voter = ''; public function addReason(string $reason): void { $this->reasons[] = $reason; } }
interface VoterInterface { const ACCESS_GRANTED = 1; const ACCESS_ABSTAIN = 0; const ACCESS_DENIED = -1; }
interface CacheableVoterInterface extends VoterInterface {}
class AuthenticatedVoter { const IS_AUTHENTICATED_VERY_RECENTLY = 'IS_AUTHENTICATED_VERY_RECENTLY'; const IS_AUTHENTICATED_RECENTLY = 'IS_AUTHENTICATED_RECENTLY'; const IS_AUTHENTICATED_FULLY = 'IS_AUTHENTICATED_FULLY'; const IS_AUTHENTICATED_REMEMBERED = 'IS_AUTHENTICATED_REMEMBERED'; const IS_AUTHENTICATED = 'IS_AUTHENTICATED'; const IS_IMPERSONATOR = 'IS_IMPERSONATOR'; const IS_REMEMBERED = 'IS_REMEMBERED'; const PUBLIC_ACCESS = 'PUBLIC_ACCESS'; }
abstract class Voter implements CacheableVoterInterface
{
    public function vote($token, mixed $subject, array $attributes, ?Vote $vote = null): int
    {
        $vote ??= new Vote();
        $vote->result = self::ACCESS_ABSTAIN;
        foreach ($attributes as $attribute) {
            if (!$this->supports($attribute, $subject)) {
                continue;
            }
            $vote->result = self::ACCESS_DENIED;
            if ($this->voteOnAttribute($attribute, $subject, $token, $vote)) {
                return $vote->result = self::ACCESS_GRANTED;
            }
        }
        return $vote->result;
    }
    public function supportsAttribute(string $attribute): bool { return true; }
    public function supportsType(string $subjectType): bool { return true; }
    abstract protected function supports(string $attribute, mixed $subject): bool;
    abstract protected function voteOnAttribute(string $attribute, mixed $subject, \Symfony\Component\Security\Core\Authentication\Token\TokenInterface $token, ?Vote $vote = null): bool;
}
}
namespace Symfony\Component\Security\Core\Authorization {
interface AuthorizationCheckerInterface { const MODELLED_BY = \Symfony\Bundle\SecurityBundle\Security::class; }
interface UserAuthorizationCheckerInterface { const MODELLED_BY = \Symfony\Bundle\SecurityBundle\Security::class; }
class AccessDecision { public string $strategy = ''; public bool $isGranted = false; public array $votes = []; }
interface AccessDecisionManagerInterface { const MODELLED_BY = AccessDecisionManager::class; }
/** Asks the voters of src/, the roles and how the user was authenticated. One that agrees is enough. */
class AccessDecisionManager implements AccessDecisionManagerInterface
{
    const IS_SHARED = true;
    private ?array $voters_ = null;
    public function __construct(private \Symfony\Component\Security\Core\Role\RoleHierarchyInterface $roles_) {}
    public function decide($token, array $attributes, mixed $object = null, $accessDecision = null, bool $allowMultipleAttributes = false): bool
    {
        $settings = \Symfony\Bundle\SecurityBundle\ModelledSecurity::config()['access_decision_manager'] ?? [];
        if (($settings['strategy'] ?? 'affirmative') !== 'affirmative' || isset($settings['strategy_service']) || isset($settings['service']) || ($settings['allow_if_all_abstain'] ?? false)) {
            \TlaPhp\unsupported('Only the strategy `affirmative` of the access_decision_manager is modelled');
        }
        $attribute = $attributes[0];
        if (is_object($attribute) && !$attribute instanceof \UnitEnum) {
            \TlaPhp\unsupported('isGranted() with an expression or a closure is not modelled');
        }
        if (is_string($attribute)) {
            $isIn = $token->getUser() !== null;
            // Who logs in in a scenario did so with a password, now.
            if ($attribute === 'PUBLIC_ACCESS' || ($isIn && in_array($attribute, ['IS_AUTHENTICATED_VERY_RECENTLY', 'IS_AUTHENTICATED_RECENTLY', 'IS_AUTHENTICATED_FULLY', 'IS_AUTHENTICATED_REMEMBERED', 'IS_AUTHENTICATED'], true))) {
                return true;
            }
            if (str_starts_with($attribute, 'ROLE_') && in_array($attribute, $this->roles_->getReachableRoleNames($token->getRoleNames()), true)) {
                return true;
            }
        }
        $this->voters_ ??= array_map(fn ($class) => \TlaPhp\Php\Container::get()->make($class), \TlaPhp\classes_of('Symfony\\Component\\Security\\Core\\Authorization\\Voter\\VoterInterface'));
        foreach ($this->voters_ as $voter) {
            if ($voter->vote($token, $object, $attributes, new Voter\Vote()) === 1) {
                return true;
            }
        }
        return false;
    }
}
}
namespace Symfony\Bundle\SecurityBundle {
class ModelledSecurity
{
    private static ?array $config = null;
    public static function config(): array { return self::$config ??= (\TlaPhp\file_has('config/packages/security.yaml', '/./') ? \TlaPhp\yaml('config/packages/security.yaml')['security'] ?? [] : []); }
}
/** Who is logged in: nobody until the process calls login(), or gives the token storage a token. */
class Security implements \Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface, \Symfony\Component\Security\Core\Authorization\UserAuthorizationCheckerInterface
{
    const IS_SHARED = true;
    public function __construct(private \Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface $tokens) {}
    public function getToken() { return $this->tokens->getToken(); }
    public function getUser(): ?\Symfony\Component\Security\Core\User\UserInterface { return $this->getToken()?->getUser(); }
    public function login($user, ?string $authenticatorName = null, ?string $firewallName = null, array $badges = [], array $attributes = []) { $this->tokens->setToken(new \Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken($user, $firewallName ?? 'main', $user->getRoles())); return null; }
    public function logout(bool $validateCsrfToken = true) { $this->tokens->setToken(null); return null; }
    private function decide($token, mixed $attribute, mixed $subject): bool { return \TlaPhp\Php\Container::get()->make(\Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface::class)->decide($token, [$attribute], $subject); }
    public function isGranted(mixed $attributes, mixed $subject = null, $accessDecision = null): bool { return $this->decide($this->getToken() ?? new \Symfony\Component\Security\Core\Authentication\Token\NullToken(), $attributes, $subject); }
    public function isGrantedForUser(\Symfony\Component\Security\Core\User\UserInterface $user, mixed $attribute, mixed $subject = null, $accessDecision = null): bool { return $this->decide(new \Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken($user, 'main', $user->getRoles()), $attribute, $subject); }
}
}
namespace Symfony\Component\PasswordHasher\Hasher {
interface UserPasswordHasherInterface { const MODELLED_BY = UserPasswordHasher::class; }
class UserPasswordHasher implements UserPasswordHasherInterface
{
    public function hashPassword(\Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface $user, string $plainPassword): string { return \password_hash($plainPassword, PASSWORD_BCRYPT); }
    public function isPasswordValid(\Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface $user, string $plainPassword): bool { return $user->getPassword() !== null && \password_verify($plainPassword, $user->getPassword()); }
}
}
namespace Symfony\Component\HttpFoundation {
class RequestStack
{
    const IS_SHARED = true;
    private array $requests = [];
    public function push(Request $request): void { $this->requests[] = $request; }
    public function pop(): ?Request { return array_pop($this->requests); }
    public function getCurrentRequest(): ?Request { return $this->requests === [] ? null : $this->requests[count($this->requests) - 1]; }
    public function getMainRequest(): ?Request { return $this->requests[0] ?? null; }
}
}
