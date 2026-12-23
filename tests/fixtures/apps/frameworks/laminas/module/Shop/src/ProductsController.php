<?php

declare(strict_types=1);

namespace Shop;

use Laminas\Db\Adapter\Exception\InvalidQueryException;
use Laminas\Db\TableGateway\TableGateway;
use Laminas\InputFilter\Factory;
use Laminas\Mvc\Controller\AbstractRestfulController;
use Laminas\View\Model\JsonModel;

class ProductsController extends AbstractRestfulController
{
    public function __construct(private readonly TableGateway $products)
    {
    }

    public function getList()
    {
        return new JsonModel(['products' => $this->products->select(static fn ($select) => $select->order('name'))->toArray()]);
    }

    public function get($id)
    {
        $product = $this->products->select(['id' => $id])->current();
        if (!$product) {
            $this->getResponse()->setStatusCode(404);
            return new JsonModel(['error' => 'No such product']);
        }
        return new JsonModel($product->getArrayCopy());
    }

    public function create($data)
    {
        $filter = (new Factory())->createInputFilter([
            'name' => ['required' => true, 'filters' => [['name' => 'StringTrim']], 'validators' => [['name' => 'StringLength', 'options' => ['max' => 60]]]],
            'price' => ['required' => false, 'validators' => [['name' => 'Regex', 'options' => ['pattern' => '/^\d+(\.\d+)?$/']]]],
            'stock' => ['required' => false, 'validators' => [['name' => 'Digits']]],
        ]);
        $filter->setData($data);
        if (!$filter->isValid()) {
            $this->getResponse()->setStatusCode(422);
            return new JsonModel(['errors' => $filter->getMessages()]);
        }
        try {
            $this->products->insert(array_filter($filter->getValues(), static fn ($value) => $value !== null));
        } catch (InvalidQueryException) {
            $this->getResponse()->setStatusCode(409);
            return new JsonModel(['error' => 'There is one already']);
        }
        $this->getResponse()->setStatusCode(201);
        return $this->get($this->products->getLastInsertValue());
    }
}
