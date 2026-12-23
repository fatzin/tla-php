<?php

declare(strict_types=1);

namespace App\Shop\Middleware;

use App\Shop\Session;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Routing\RouteContext;

final class NeedUserMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly Session $session, private readonly ResponseFactoryInterface $responses)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($request->getAttribute('user') === null) {
            $this->session->flash('error', 'Log in first');
            return $this->responses->createResponse(302)->withHeader('Location', RouteContext::fromRequest($request)->getRouteParser()->urlFor('login', [], ['back' => $request->getUri()->getPath()]));
        }
        return $handler->handle($request);
    }
}
