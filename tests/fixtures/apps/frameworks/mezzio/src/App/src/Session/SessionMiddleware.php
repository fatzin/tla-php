<?php

declare(strict_types=1);

namespace App\Session;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** The session of PHP, with a cookie that is a header of the response and not one that PHP sends. */
final class SessionMiddleware implements MiddlewareInterface
{
    private const array SETTINGS = ['use_cookies' => false, 'use_only_cookies' => true, 'cache_limiter' => ''];

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $id = $request->getCookieParams()['PHPSESSID'] ?? '';
        $data = [];
        if ($id !== '') {
            session_id($id);
            session_start(self::SETTINGS + ['read_and_close' => true]);
            $data = $_SESSION;
        }
        $session = new Session($data, $data);
        $response = $handler->handle($request->withAttribute(Session::class, $session));
        if (!$session->isRenewed() && !$session->isChanged()) {
            return $response;
        }
        $isNew = $id === '' || $session->isRenewed();
        if ($isNew) {
            if ($id !== '') {
                session_start(self::SETTINGS);
                session_destroy();
            }
            session_id($id = bin2hex(random_bytes(16)));
        }
        session_start(self::SETTINGS);
        $_SESSION = $session->toArray();
        session_write_close();
        return $isNew ? $response->withAddedHeader('Set-Cookie', "PHPSESSID={$id}; Path=/; HttpOnly; SameSite=Lax") : $response;
    }
}
