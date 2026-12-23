<?php

namespace Checks;

use Psr\Http\Message\{MessageInterface, ResponseInterface, ServerRequestInterface, StreamInterface, UriInterface, RequestInterface};
use Psr\Http\Server\RequestHandlerInterface;
use Slim\HttpCache\Cache;
use TlaPhp\Php\Attribute\{Invariant, Values};

trait Message
{
    /** @var array<string, string> */
    public array $headers = [];
    public function getProtocolVersion(): string { return '1.1'; }
    public function withProtocolVersion(string $version): MessageInterface { return $this; }
    public function getHeaders(): array { return $this->headers; }
    public function hasHeader(string $name): bool { return isset($this->headers[$name]); }
    public function getHeader(string $name): array { return isset($this->headers[$name]) ? [$this->headers[$name]] : []; }
    public function getHeaderLine(string $name): string { return $this->headers[$name] ?? ''; }
    public function withHeader(string $name, $value): MessageInterface { $copy = clone $this; $copy->headers[$name] = $value; return $copy; }
    public function withAddedHeader(string $name, $value): MessageInterface { return $this->withHeader($name, $value); }
    public function withoutHeader(string $name): MessageInterface { $copy = clone $this; unset($copy->headers[$name]); return $copy; }
    public function getBody(): StreamInterface { throw new \LogicException(); }
    public function withBody(StreamInterface $body): MessageInterface { return $this; }
}

final class Response implements ResponseInterface
{
    use Message;
    private int $status = 200;
    public function __construct(array $headers) { $this->headers = $headers; }
    public function getStatusCode(): int { return $this->status; }
    public function withStatus(int $code, string $reasonPhrase = ''): ResponseInterface { $copy = clone $this; $copy->status = $code; return $copy; }
    public function getReasonPhrase(): string { return ''; }
}

final class Request implements ServerRequestInterface
{
    use Message;
    public function __construct(array $headers) { $this->headers = $headers; }
    public function getRequestTarget(): string { return '/'; }
    public function withRequestTarget(string $requestTarget): RequestInterface { return $this; }
    public function getMethod(): string { return 'GET'; }
    public function withMethod(string $method): RequestInterface { return $this; }
    public function getUri(): UriInterface { throw new \LogicException(); }
    public function withUri(UriInterface $uri, bool $preserveHost = false): RequestInterface { return $this; }
    public function getServerParams(): array { return []; }
    public function getCookieParams(): array { return []; }
    public function withCookieParams(array $cookies): ServerRequestInterface { return $this; }
    public function getQueryParams(): array { return []; }
    public function withQueryParams(array $query): ServerRequestInterface { return $this; }
    public function getUploadedFiles(): array { return []; }
    public function withUploadedFiles(array $uploadedFiles): ServerRequestInterface { return $this; }
    public function getParsedBody() { return null; }
    public function withParsedBody($data): ServerRequestInterface { return $this; }
    public function getAttributes(): array { return []; }
    public function getAttribute(string $name, $default = null) { return $default; }
    public function withAttribute(string $name, $value): ServerRequestInterface { return $this; }
    public function withoutAttribute(string $name): ServerRequestInterface { return $this; }
}

final class Handler implements RequestHandlerInterface
{
    public function __construct(private Response $response) {}
    public function handle(ServerRequestInterface $request): ResponseInterface { return $this->response; }
}

/** The real Slim\HttpCache\Cache. The browser sends back what it got; the page changes within the same second or later. */
final class SlimHttpCacheCheck
{
    private const DATES = ['Thu, 01 Jan 2026 00:00:00 GMT', 'Thu, 01 Jan 2026 00:00:01 GMT', 'Thu, 01 Jan 2026 00:00:02 GMT'];
    private int $version = 1;
    private int $changedAt = 0;
    private int $browserHas = 0;
    private int $browserSince = 0;
    private bool $showsAnOldPage = false;

    public function change(#[Values(0, 1)] int $secondsLater): void
    {
        if ($this->version < 3) {
            $this->version++;
            $this->changedAt += $secondsLater;
        }
    }

    public function reload(): void
    {
        $request = new Request($this->browserHas === 0 ? [] : [
            'If-None-Match' => 'v' . $this->browserHas,
            'If-Modified-Since' => self::DATES[$this->browserSince],
        ]);
        $page = new Response(['ETag' => 'v' . $this->version, 'Last-Modified' => self::DATES[$this->changedAt]]);
        $answer = (new Cache())->process($request, new Handler($page));
        if ($answer->getStatusCode() === 304) {
            $this->showsAnOldPage = $this->browserHas !== $this->version;
        } else {
            $this->browserHas = $this->version;
            $this->browserSince = $this->changedAt;
            $this->showsAnOldPage = false;
        }
    }

    #[Invariant]
    public function neverSaysThatAChangedPageIsUnchanged(): bool { return !$this->showsAnOldPage; }
}
