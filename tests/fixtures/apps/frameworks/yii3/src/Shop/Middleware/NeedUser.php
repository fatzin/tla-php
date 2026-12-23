<?php

declare(strict_types=1);

namespace App\Shop\Middleware;

use App\Shop\Answers;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\Session\Flash\FlashInterface;
use Yiisoft\Session\SessionInterface;

final readonly class NeedUser implements MiddlewareInterface
{
    public function __construct(private SessionInterface $session, private FlashInterface $flash, private Answers $answers)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $user = $this->session->get('user');
        if ($user === null) {
            $this->flash->add('messages', 'Log in first');
            return $this->answers->redirect('login', ['back' => $request->getUri()->getPath()]);
        }
        return $handler->handle($request->withAttribute('user', $user));
    }
}
