<?php

declare(strict_types=1);

namespace App\Shop;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Yiisoft\Http\Status;
use Yiisoft\Router\UrlGeneratorInterface;

final readonly class Answers
{
    public function __construct(private ResponseFactoryInterface $responses, private UrlGeneratorInterface $urls)
    {
    }

    public function say(?array $data, int $status = Status::OK): ResponseInterface
    {
        $response = $this->responses->createResponse($status)->withHeader('Content-Type', 'application/json');
        $response->getBody()->write(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        return $response;
    }

    public function sayNothing(): ResponseInterface
    {
        return $this->responses->createResponse(Status::NO_CONTENT);
    }

    public function redirect(string $route, array $query = [], int $status = Status::FOUND): ResponseInterface
    {
        return $this->responses->createResponse($status)->withHeader('Location', $this->urls->generate($route, [], $query));
    }
}
