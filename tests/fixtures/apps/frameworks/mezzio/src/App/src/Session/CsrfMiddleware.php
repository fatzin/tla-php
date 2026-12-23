<?php

declare(strict_types=1);

namespace App\Session;

use Laminas\Diactoros\Response\TextResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** A token is good until it was used. */
final class CsrfMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $session = $request->getAttribute(Session::class);
        if ($request->getMethod() === 'POST') {
            $token = $request->getParsedBody()['__csrf'] ?? '';
            if (!hash_equals((string) $session->take('token'), $token) || $token === '') {
                return new TextResponse('The form is too old', 412);
            }
        }
        return $handler->handle($request);
    }

    public static function makeToken(Session $session): string
    {
        $token = $session->get('token') ?? bin2hex(random_bytes(16));
        $session->set('token', $token);
        return $token;
    }
}
