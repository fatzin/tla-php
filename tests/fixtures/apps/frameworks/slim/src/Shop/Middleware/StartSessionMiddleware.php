<?php

declare(strict_types=1);

namespace App\Shop\Middleware;

use App\Shop\Session;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class StartSessionMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly Session $session)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->session->start();
        try {
            return $handler->handle($request->withAttribute('user', $this->session->get('user')));
        } finally {
            session_write_close();
        }
    }
}
