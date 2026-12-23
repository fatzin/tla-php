<?php

declare(strict_types=1);

namespace App\Shop;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\IntegrityException;
use Yiisoft\Db\Expression\Expression;
use Yiisoft\Db\Query\Query;
use Yiisoft\Router\HydratorAttribute\RouteArgument;

final readonly class Products
{
    public function __construct(private ConnectionInterface $db, private ResponseFactoryInterface $responses)
    {
    }

    public function list(): ResponseInterface
    {
        return $this->say((new Query($this->db))->from('products')->orderBy('name')->all());
    }

    public function show(#[RouteArgument('id')] int $id): ResponseInterface
    {
        $product = $this->find($id);
        return $product === null ? $this->say(['error' => 'No such product'], 404) : $this->say($product);
    }

    public function add(ServerRequestInterface $request): ResponseInterface
    {
        $data = (array) $request->getParsedBody();
        if (($data['name'] ?? '') === '') {
            return $this->say(['errors' => ['name' => 'A product needs a name']], 422);
        }
        try {
            $this->db->createCommand()->insert('products', array_intersect_key($data, ['name' => 1, 'price' => 1, 'stock' => 1]))->execute();
        } catch (IntegrityException) {
            return $this->say(['error' => 'There is one already'], 409);
        }
        return $this->say($this->find((int) $this->db->getLastInsertId()), 201);
    }

    public function take(#[RouteArgument('id')] int $id): ResponseInterface
    {
        $product = $this->find($id);
        if ($product === null || $product['stock'] < 1) {
            return $this->say(['error' => $product === null ? 'No such product' : 'Sold out'], $product === null ? 404 : 409);
        }
        $this->db->createCommand()->update('products', ['stock' => $product['stock'] - 1], ['id' => $id])->execute();
        $this->db->createCommand()->insert('sales', ['product_id' => $id, 'sold_at' => new Expression('NOW()')])->execute();
        return $this->say(['left' => $product['stock'] - 1]);
    }

    public function takeSafely(#[RouteArgument('id')] int $id): ResponseInterface
    {
        return $this->db->transaction(function () use ($id): ResponseInterface {
            $taken = $this->db->createCommand()->update('products', ['stock' => new Expression('stock - 1')], ['and', ['id' => $id], ['>', 'stock', 0]])->execute();
            if ($taken === 0) {
                return $this->say(['error' => 'Sold out'], 409);
            }
            $this->db->createCommand()->insert('sales', ['product_id' => $id])->execute();
            return $this->say(['left' => $this->find($id)['stock']]);
        });
    }

    private function find(int $id): ?array
    {
        return (new Query($this->db))->from('products')->where(['id' => $id])->one();
    }

    private function say(?array $data, int $status = 200): ResponseInterface
    {
        $response = $this->responses->createResponse($status)->withHeader('Content-Type', 'application/json');
        $response->getBody()->write(json_encode($data, JSON_THROW_ON_ERROR));
        return $response;
    }
}
