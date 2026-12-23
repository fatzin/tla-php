<?php

declare(strict_types=1);

namespace App\Controller;

use Cake\Cache\Cache;
use Cake\Http\Exception\ConflictException;
use Cake\Http\Response;
use Cake\ORM\Query\SelectQuery;
use RuntimeException;

class OrdersController extends AppController
{
    protected array $paginate = ['limit' => 2, 'maxLimit' => 10, 'order' => ['Orders.id' => 'DESC'], 'sortableFields' => ['id', 'total']];

    public function index(): Response
    {
        $state = $this->request->getQuery('state');
        $query = $this->Orders->find('withLines')->contain(['Users' => ['fields' => ['id', 'name']]])->select(['Orders.id', 'Orders.user_id', 'Orders.state', 'Orders.total']);
        $orders = $this->paginate($state === null ? $query : $query->find('inState', state: $state));
        return $this->say(['orders' => $orders->items(), 'pages' => $orders->pageCount(), 'next' => $orders->hasNextPage(), 'total' => $orders->totalCount()]);
    }

    public function view(int $id): Response
    {
        return $this->say($this->Orders->get($id, finder: 'withLines'));
    }

    public function add(): Response
    {
        $order = $this->Orders->newEntity($this->request->getData(), ['associated' => ['OrderLines']]);
        if ($order->hasErrors()) {
            return $this->say(['errors' => $order->getErrors()], 422);
        }
        $this->Orders->getConnection()->enableSavePoints();
        return $this->Orders->place($order) ? $this->say($this->Orders->get($order->id, finder: 'withLines'), 201) : $this->say(['errors' => $order->getErrors()], 409);
    }

    public function edit(int $id): Response
    {
        $order = $this->Orders->get($id);
        if ($order->version !== $this->request->getData('version')) {
            throw new ConflictException('Somebody changed it');
        }
        $order = $this->Orders->patchEntity($order, $this->request->getData(), ['fields' => ['state']]);
        $order->version++;
        return $this->Orders->save($order) ? $this->say(['version' => $order->version]) : $this->say(['errors' => $order->getErrors()], 422);
    }

    public function editSafely(int $id): Response
    {
        $version = $this->request->getData('version');
        $changed = $this->Orders->updateAll(['state' => $this->request->getData('state'), 'version' => $version + 1], ['id' => $id, 'version' => $version]);
        return $changed === 1 ? $this->say(['version' => $version + 1]) : throw new ConflictException('Somebody changed it');
    }

    public function delete(int $id): Response
    {
        $order = $this->Orders->get($id, contain: ['OrderLines']);
        $this->Orders->deleteOrFail($order);
        return $this->response->withStatus(204);
    }

    public function cancelSafely(int $id): Response
    {
        $this->Orders->getConnection()->transactional(function () use ($id): void {
            $order = $this->Orders->find()->where(['Orders.id' => $id])->contain('OrderLines', fn (SelectQuery $query) => $query->orderByAsc('OrderLines.id'))->epilog('FOR UPDATE')->firstOrFail();
            $this->Orders->deleteOrFail($order, ['atomic' => false]);
        });
        return $this->response->withStatus(204);
    }

    public function report(): Response
    {
        return $this->say(Cache::remember('report', fn () => [
            'paid' => (float) $this->Orders->find('inState', state: 'paid')->all()->sumOf('total'),
            'in_stock' => (int) $this->fetchTable('Products')->find()->select(['sum' => $this->fetchTable('Products')->find()->func()->sum('stock')])->disableHydration()->first()['sum'],
        ]));
    }

    public function broken(): never
    {
        throw new RuntimeException('This page is broken');
    }
}
