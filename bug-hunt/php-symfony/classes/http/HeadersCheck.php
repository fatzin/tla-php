<?php
namespace Scratch;

use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\Cookie;
use TlaPhp\Php\Attribute\{Invariant, Values, Ignore};

/** Cache-Control of a response: private/public are exclusive in the computed header. */
final class HeadersCheck extends ResponseHeaderBag
{
    public function set(#[Values('Cache-Control')] string $key, #[Values('public', 'private', 'no-store', 'max-age=10', '')] string|array|null $values, bool $replace = true): void
    {
        parent::set($key, $values, $replace);
    }

    #[Ignore('not about Cache-Control')]
    public function has(string $key): bool { return parent::has($key); }
    #[Ignore('not about Cache-Control')]
    public function remove(string $key): void { parent::remove($key); }
    #[Ignore('not about Cache-Control')]
    public function setCookie(Cookie $cookie): void { parent::setCookie($cookie); }
    #[Ignore('not about Cache-Control')]
    public function removeCookie(string $name, ?string $path = '/', ?string $domain = null): void { parent::removeCookie($name, $path, $domain); }
    #[Ignore('not about Cache-Control')]
    public function clearCookie(string $name, ?string $path = '/', ?string $domain = null, bool $secure = false, bool $httpOnly = true, ?string $sameSite = null, bool $partitioned = false): void { parent::clearCookie($name, $path, $domain, $secure, $httpOnly, $sameSite, $partitioned); }
    #[Ignore('not about Cache-Control')]
    public function makeDisposition(string $disposition, string $filename, string $filenameFallback = ''): string { return parent::makeDisposition($disposition, $filename, $filenameFallback); }

    #[Invariant]
    public function notBothPublicAndPrivate(): bool
    {
        $h = $this->get('Cache-Control');
        return !(str_contains((string) $h, 'public') && str_contains((string) $h, 'private'));
    }
}
