<?php

declare(strict_types=1);

namespace App\Shop\Middleware;

use App\Shop\Session;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpForbiddenException;

final class CsrfMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly Session $session)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $token = $this->session->getToken();
        if (!in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true) && !hash_equals($token, (string) ($request->getParsedBody()['token'] ?? $request->getHeaderLine('X-Token')))) {
            throw new HttpForbiddenException($request, 'The form is too old');
        }
        return $handler->handle($request->withAttribute('token', $token));
    }
}
