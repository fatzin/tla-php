<?php

declare(strict_types=1);

namespace App\Shop;

use App\Shop\Input\NewOrder;
use Psr\Http\Message\ResponseInterface;
use Yiisoft\Http\Status;
use Yiisoft\Input\Http\Attribute\Parameter\Body;
use Yiisoft\Input\Http\Attribute\Parameter\Query;
use Yiisoft\Router\HydratorAttribute\RouteArgument;
use Yiisoft\Router\UrlGeneratorInterface;

final readonly class Orders
{
    public function __construct(private OrderRepository $orders, private Answers $answers)
    {
    }

    public function list(#[Query('page')] int $page = 1, #[Query('state')] ?string $state = null): ResponseInterface
    {
        return $this->answers->say($this->orders->page(max(1, $page), $state));
    }

    public function show(#[RouteArgument('id')] int $id): ResponseInterface
    {
        $order = $this->orders->find($id);
        return $order === null ? $this->refuse() : $this->answers->say($order);
    }

    public function add(NewOrder $input, UrlGeneratorInterface $urls): ResponseInterface
    {
        if (!$input->getValidationResult()->isValid()) {
            return $this->answers->say(['errors' => $input->getValidationResult()->getErrorMessagesIndexedByPath()], Status::UNPROCESSABLE_ENTITY);
        }
        try {
            $id = $this->orders->add($input->user, $input->lines);
        } catch (SoldOut $error) {
            return $this->refuse($error->getMessage(), Status::CONFLICT);
        }
        return $this->answers->say($this->orders->find($id), Status::CREATED)->withHeader('Location', $urls->generate('orders/show', ['id' => $id]));
    }

    public function edit(#[RouteArgument('id')] int $id, #[Body('version')] int $version, #[Body('state')] string $state): ResponseInterface
    {
        $order = $this->orders->find($id);
        if ($order === null || $order['version'] !== $version) {
            return $order === null ? $this->refuse() : $this->refuse('Somebody changed it', Status::CONFLICT);
        }
        $this->orders->save($id, ['state' => $state, 'version' => $version + 1]);
        return $this->answers->say(['version' => $version + 1]);
    }

    public function editSafely(#[RouteArgument('id')] int $id, #[Body('version')] int $version, #[Body('state')] string $state): ResponseInterface
    {
        $changed = $this->orders->save($id, ['state' => $state, 'version' => $version + 1], ['version' => $version]);
        return $changed === 1 ? $this->answers->say(['version' => $version + 1]) : $this->refuse('Somebody changed it', Status::CONFLICT);
    }

    public function cancel(#[RouteArgument('id')] int $id): ResponseInterface
    {
        $order = $this->orders->find($id);
        if ($order === null) {
            return $this->refuse();
        }
        $this->orders->cancel($order);
        return $this->answers->sayNothing();
    }

    public function cancelSafely(#[RouteArgument('id')] int $id): ResponseInterface
    {
        return $this->orders->cancelSafely($id) ? $this->answers->sayNothing() : $this->refuse();
    }

    public function report(): ResponseInterface
    {
        return $this->answers->say($this->orders->report());
    }

    private function refuse(string $why = 'No such order', int $status = Status::NOT_FOUND): ResponseInterface
    {
        return $this->answers->say(['error' => $why], $status);
    }
}
