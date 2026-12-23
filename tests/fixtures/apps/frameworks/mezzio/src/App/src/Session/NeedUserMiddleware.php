<?php

declare(strict_types=1);

namespace App\Session;

use Laminas\Diactoros\Response\RedirectResponse;
use Mezzio\Helper\UrlHelper;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class NeedUserMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly UrlHelper $urls)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $session = $request->getAttribute(Session::class);
        if ($session->get('user') === null) {
            $session->set('message', 'Log in first');
            return new RedirectResponse($this->urls->generate('login', [], ['back' => (string) $request->getUri()->getPath()]));
        }
        return $handler->handle($request);
    }
}
