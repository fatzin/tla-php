<?php

declare(strict_types=1);

namespace App\Controller;

use Cake\Http\Response;
use Cake\I18n\DateTime;

class ProductsController extends AppController
{
    public function index(): Response
    {
        return $this->say($this->Products->find()->orderBy(['name' => 'ASC'])->all());
    }

    public function view(int $id): Response
    {
        return $this->say($this->Products->get($id));
    }

    public function add(): Response
    {
        $product = $this->Products->newEntity($this->request->getData());
        return $this->Products->save($product) ? $this->say($product, 201) : $this->say(['errors' => $product->getErrors()], 422);
    }

    public function take(int $id): Response
    {
        $product = $this->Products->get($id);
        if ($product->stock < 1) {
            return $this->say(['error' => 'Sold out'], 409);
        }
        $product->stock--;
        $this->Products->saveOrFail($product);
        $this->Products->Sales->saveOrFail($this->Products->Sales->newEntity(['product_id' => $id, 'sold_at' => DateTime::now()]));
        return $this->say(['left' => $product->stock]);
    }

    public function takeSafely(int $id): Response
    {
        $left = $this->Products->getConnection()->transactional(function () use ($id): ?int {
            $product = $this->Products->find()->where(['id' => $id])->epilog('FOR UPDATE')->firstOrFail();
            if ($product->stock < 1) {
                return null;
            }
            $product->stock--;
            $this->Products->saveOrFail($product, ['atomic' => false]);
            $this->Products->Sales->saveOrFail($this->Products->Sales->newEntity(['product_id' => $id]), ['atomic' => false]);
            return $product->stock;
        });
        return $left === null ? $this->say(['error' => 'Sold out'], 409) : $this->say(['left' => $left]);
    }

    private function say(mixed $data, int $status = 200): Response
    {
        return $this->response->withType('application/json')->withStatus($status)->withStringBody(json_encode($data, JSON_THROW_ON_ERROR));
    }
}
