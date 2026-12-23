<?php

declare(strict_types=1);

namespace App\Shop;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpBadRequestException;
use Slim\Exception\HttpNotFoundException;

final class Orders
{
    private const array STATES = ['open', 'paid', 'sent'];

    public function __construct(private readonly OrderRepository $orders, private readonly ReportCache $cache)
    {
    }

    public function list(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $page = max(1, (int) ($query['page'] ?? 1));
        $found = $this->orders->page($page, $query['state'] ?? null);
        return $this->say($response->withHeader('Link', $page < $found['pages'] ? '</orders?page=' . ($page + 1) . '>; rel="next"' : ''), $found);
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        return $this->say($response, $this->orders->find((int) $args['id']) ?? throw new HttpNotFoundException($request, 'No such order'));
    }

    public function add(Request $request, Response $response): Response
    {
        $data = $this->readBody($request);
        $errors = [];
        if (!is_int($data['user_id'] ?? null)) {
            $errors['user_id'] = 'Who?';
        }
        foreach ($data['lines'] ?? [] as $index => $line) {
            if (!is_int($line['product_id'] ?? null) || !is_int($line['amount'] ?? null) || $line['amount'] < 1) {
                $errors["lines.{$index}"] = 'A product and how many';
            }
        }
        if ($errors !== []) {
            return $this->say($response, compact('errors'), 422);
        }
        try {
            $id = $this->orders->add($data['user_id'], $data['lines']);
        } catch (SoldOut $error) {
            return $this->say($response, ['error' => $error->getMessage(), 'product' => $error->product], 409);
        }
        return $this->say($response->withHeader('Location', "/orders/{$id}"), $this->orders->find($id), 201);
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        $data = $this->readBody($request);
        $order = $this->orders->find((int) $args['id']) ?? throw new HttpNotFoundException($request, 'No such order');
        if ($order['version'] !== $data['version']) {
            return $this->say($response, ['error' => 'Somebody changed it'], 409);
        }
        if (!in_array($data['state'], self::STATES, true)) {
            return $this->say($response, ['errors' => ['state' => 'One of ' . implode(', ', self::STATES)]], 422);
        }
        $this->orders->save($order['id'], $data['state'], $order['version'] + 1);
        return $this->say($response, ['version' => $order['version'] + 1]);
    }

    public function editSafely(Request $request, Response $response, array $args): Response
    {
        $data = $this->readBody($request);
        return $this->orders->change((int) $args['id'], $data['state'], $data['version']) ? $this->say($response, ['version' => $data['version'] + 1]) : $this->say($response, ['error' => 'Somebody changed it'], 409);
    }

    public function cancel(Request $request, Response $response, array $args): Response
    {
        $this->orders->cancel($this->orders->find((int) $args['id']) ?? throw new HttpNotFoundException($request, 'No such order'));
        $this->cache->forget();
        return $response->withStatus(204);
    }

    public function cancelSafely(Request $request, Response $response, array $args): Response
    {
        $this->orders->atomic(fn () => $this->orders->cancel($this->orders->find((int) $args['id'], isLocked: true) ?? throw new HttpNotFoundException($request, 'No such order')));
        $this->cache->forget();
        return $response->withStatus(204);
    }

    public function report(Request $request, Response $response): Response
    {
        return $this->say($response, $this->cache->get($this->orders->count(...)));
    }

    private function readBody(Request $request): array
    {
        return $request->getParsedBody() ?? throw new HttpBadRequestException($request, 'This is no JSON');
    }

    private function say(Response $response, array $data, int $status = 200): Response
    {
        $response->getBody()->write(json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        return $response->withStatus($status)->withHeader('Content-Type', 'application/json');
    }
}
