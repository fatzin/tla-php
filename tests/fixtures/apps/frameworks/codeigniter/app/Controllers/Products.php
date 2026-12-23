<?php

namespace App\Controllers;

use App\Models\ProductModel;
use CodeIgniter\RESTful\ResourceController;

class Products extends ResourceController
{
    protected $modelName = ProductModel::class;
    protected $format = 'json';

    public function index()
    {
        return $this->respond($this->model->orderBy('name')->findAll());
    }

    public function show($id = null)
    {
        $product = $this->model->find($id);
        return $product === null ? $this->failNotFound('No such product') : $this->respond($product);
    }

    public function create()
    {
        $id = $this->model->insert($this->request->getPost(['name', 'price', 'stock']) + ['stock' => 0]);
        return $id === false ? $this->failValidationErrors($this->model->errors()) : $this->respondCreated($this->model->find($id));
    }

    public function take($id)
    {
        $product = $this->model->find($id);
        if ($product === null) {
            return $this->failNotFound('No such product');
        }
        if ($product['stock'] < 1) {
            return $this->failResourceExists('Sold out');
        }
        $this->model->update($id, ['stock' => $product['stock'] - 1]);
        db_connect()->table('sales')->insert(['product_id' => $id, 'sold_at' => date('Y-m-d H:i:s')]);
        return $this->respond(['left' => $product['stock'] - 1]);
    }

    public function takeSafely($id)
    {
        $db = db_connect();
        $db->transStart();
        $db->table('products')->set('stock', 'stock - 1', false)->where('id', $id)->where('stock >', 0)->update();
        $isTaken = $db->affectedRows() === 1;
        if ($isTaken) {
            $db->table('sales')->insert(['product_id' => $id]);
        }
        $db->transComplete();
        return $isTaken ? $this->respond(['left' => $this->model->find($id)['stock']]) : $this->failResourceExists('Sold out');
    }
}
