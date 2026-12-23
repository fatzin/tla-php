<?php

declare(strict_types=1);

namespace App\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpUnauthorizedException;

final class RequireCustomer implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $customer = $request->getHeaderLine('X-Customer');
        if ($customer === '') {
            throw new HttpUnauthorizedException($request);
        }

        return $handler->handle($request->withAttribute('customer', (int) $customer));
    }
}
