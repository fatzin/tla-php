<?php

declare(strict_types=1);

namespace App\Middleware;

use Cake\Http\Response;
use Cake\Routing\Router;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

class NeedUserMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $session = $request->getAttribute('session');
        if ($session->read('Auth.id') === null) {
            $request->getAttribute('flash')->error('Log in first');
            return (new Response())->withStatus(302)->withLocation(Router::url(['controller' => 'Users', 'action' => 'login', '?' => ['redirect' => $request->getUri()->getPath()]]));
        }
        return $handler->handle($request);
    }
}
