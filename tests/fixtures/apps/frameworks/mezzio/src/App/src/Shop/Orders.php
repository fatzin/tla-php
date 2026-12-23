<?php

declare(strict_types=1);

namespace App\Shop;

use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\Response\JsonResponse;
use Mezzio\Helper\ServerUrlHelper;
use Mezzio\Helper\UrlHelper;
use Mezzio\Router\RouteResult;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class Orders implements RequestHandlerInterface
{
    public function __construct(private readonly OrderGateway $orders, private readonly ReportCache $cache, private readonly UrlHelper $urls, private readonly ServerUrlHelper $server)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $id = (int) $request->getAttribute('id');
        $data = $request->getParsedBody() ?? [];
        return match ($request->getAttribute(RouteResult::class)->getMatchedRouteName()) {
            'orders.list' => $this->list($request->getQueryParams()),
            'orders.show' => ($order = $this->orders->find($id)) === null ? $this->refuse() : new JsonResponse($order),
            'orders.add' => $this->add($data),
            'orders.edit' => $this->edit($id, $data),
            'orders.edit-safely' => $this->orders->change($id, $data['state'], $data['version']) ? new JsonResponse(['version' => $data['version'] + 1]) : $this->refuse('Somebody changed it', 409),
            'orders.cancel' => $this->cancel($this->orders->find($id)),
            'orders.cancel-safely' => $this->cancel(fn () => $this->orders->find($id, isLocked: true)),
            'report' => new JsonResponse($this->cache->get($this->orders->count(...))),
        };
    }

    private function list(array $query): ResponseInterface
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $found = $this->orders->page($page, $query['state'] ?? null);
        return new JsonResponse($found + ['next' => $page < $found['pages'] ? $this->server->generate($this->urls->generate('orders.list', [], ['page' => $page + 1])) : null]);
    }

    private function add(array $data): ResponseInterface
    {
        $lines = array_filter($data['lines'] ?? [], static fn ($line) => is_int($line['product_id'] ?? null) && ($line['amount'] ?? 0) > 0);
        if (!is_int($data['user_id'] ?? null) || $lines === [] || $lines !== $data['lines']) {
            return $this->refuse('Who buys what?', 422);
        }
        try {
            $id = $this->orders->add($data['user_id'], $lines);
        } catch (SoldOut $error) {
            return $this->refuse($error->getMessage(), 409);
        }
        return new JsonResponse($this->orders->find($id), 201, ['Location' => $this->urls->generate('orders.show', ['id' => $id])]);
    }

    private function edit(int $id, array $data): ResponseInterface
    {
        $order = $this->orders->find($id);
        if ($order === null || $order['version'] !== $data['version']) {
            return $order === null ? $this->refuse() : $this->refuse('Somebody changed it', 409);
        }
        if (!in_array($data['state'], ['open', 'paid', 'sent'], true)) {
            return $this->refuse('There is no such state', 422);
        }
        $this->orders->save($id, $data['state'], $order['version'] + 1);
        return new JsonResponse(['version' => $order['version'] + 1]);
    }

    private function cancel(callable|array|null $order): ResponseInterface
    {
        if ($order === null || !$this->orders->cancel($order)) {
            return $this->refuse();
        }
        $this->cache->forget();
        return new EmptyResponse();
    }

    private function refuse(string $why = 'No such order', int $status = 404): ResponseInterface
    {
        return new JsonResponse(['error' => $why], $status);
    }
}
