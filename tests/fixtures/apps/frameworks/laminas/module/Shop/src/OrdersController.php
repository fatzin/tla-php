<?php

declare(strict_types=1);

namespace Shop;

use Laminas\InputFilter\CollectionInputFilter;
use Laminas\InputFilter\Factory;
use Laminas\InputFilter\InputFilter;
use Laminas\Mvc\Controller\AbstractRestfulController;
use Laminas\View\Model\JsonModel;

class OrdersController extends AbstractRestfulController
{
    public function __construct(private readonly OrdersTable $orders, private readonly ReportCache $cache)
    {
    }

    public function getList()
    {
        return new JsonModel($this->orders->page(max(1, (int) $this->params()->fromQuery('page', 1)), $this->params()->fromQuery('state')));
    }

    public function get($id)
    {
        $order = $this->orders->find((int) $id);
        return $order === null ? $this->refuse() : new JsonModel($order);
    }

    public function create($data)
    {
        $number = ['required' => true, 'validators' => [['name' => 'Digits', 'break_chain_on_failure' => true], ['name' => 'GreaterThan', 'options' => ['min' => 0]]]];
        $lines = (new CollectionInputFilter())->setIsRequired(true)->setInputFilter((new Factory())->createInputFilter(['product_id' => $number, 'amount' => $number]));
        $filter = (new InputFilter())->add($number, 'user_id')->add($lines, 'lines');
        if (!$filter->setData($data)->isValid()) {
            $this->getResponse()->setStatusCode(422);
            return new JsonModel(['errors' => $filter->getMessages()]);
        }
        ['user_id' => $user, 'lines' => $lines] = $filter->getValues();
        try {
            $id = $this->orders->add($user, $lines);
        } catch (SoldOut $error) {
            return $this->refuse($error->getMessage(), 409);
        }
        $this->getResponse()->setStatusCode(201)->getHeaders()->addHeaderLine('Location', $this->url()->fromRoute('orders', ['id' => $id]));
        return $this->get($id);
    }

    public function update($id, $data)
    {
        $order = $this->orders->find((int) $id);
        if ($order === null || (int) $order['version'] !== $data['version']) {
            return $order === null ? $this->refuse() : $this->refuse('Somebody changed it', 409);
        }
        $this->orders->save((int) $id, ['state' => $data['state'], 'version' => $data['version'] + 1]);
        return new JsonModel(['version' => $data['version'] + 1]);
    }

    /** PATCH /orders/1/state */
    public function stateAction()
    {
        ['state' => $state, 'version' => $version] = json_decode($this->getRequest()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $changed = $this->orders->save((int) $this->params('id'), ['state' => $state, 'version' => $version + 1], ['version' => $version]);
        return $changed === 1 ? new JsonModel(['version' => $version + 1]) : $this->refuse('Somebody changed it', 409);
    }

    public function delete($id)
    {
        $order = $this->orders->find((int) $id);
        if ($order === null) {
            return $this->refuse();
        }
        $this->orders->cancel($order);
        return $this->getResponse()->setStatusCode(204);
    }

    public function cancelAction()
    {
        return $this->orders->cancelSafely((int) $this->params('id')) ? $this->getResponse()->setStatusCode(204) : $this->refuse();
    }

    public function reportAction()
    {
        return new JsonModel($this->cache->get($this->orders->count(...)));
    }

    public function brokenAction()
    {
        throw new \RuntimeException('This page is broken');
    }

    private function refuse(string $why = 'No such order', int $status = 404): JsonModel
    {
        $this->getResponse()->setStatusCode($status);
        return new JsonModel(['error' => $why]);
    }
}
