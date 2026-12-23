<?php

declare(strict_types=1);

namespace App\Shop\Middleware;

use App\Shop\Answers;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\RequestProvider\RequestProviderInterface;

/** Reads a body of JSON, for the inputs of the actions. */
final readonly class JsonBody implements MiddlewareInterface
{
    public function __construct(private Answers $answers, private RequestProviderInterface $current)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (str_starts_with($request->getHeaderLine('Content-Type'), 'application/json')) {
            $data = json_decode((string) $request->getBody(), true);
            if (!is_array($data)) {
                return $this->answers->say(['error' => 'This is no JSON: ' . preg_replace('/ near location .*/', '', json_last_error_msg())], 400);
            }
            $request = $request->withParsedBody($data);
            $this->current->set($request);
        }
        return $handler->handle($request);
    }
}
