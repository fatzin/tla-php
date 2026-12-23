<?php

namespace App\Controllers;

use App\Models\OrderModel;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\RESTful\ResourceController;

class Orders extends ResourceController
{
    protected $modelName = OrderModel::class;
    protected $format = 'json';

    public function index()
    {
        $state = $this->request->getGet('state');
        $orders = $this->model->select('orders.id, orders.state, orders.total, users.name AS customer')->join('users', 'users.id = orders.user_id')
            ->when($state, static fn ($query, $state) => $query->where('orders.state', $state))->orderBy('orders.id', 'DESC')->paginate(2);
        return $this->respond(['orders' => $this->model->withLines($orders), 'pages' => $this->model->pager->getPageCount(), 'next' => $this->model->pager->getNextPageURI(), 'total' => $this->model->pager->getTotal()]);
    }

    public function show($id = null)
    {
        $order = $this->model->select('id, state, total, version')->find($id) ?? throw PageNotFoundException::forPageNotFound("No order {$id}");
        return $this->respond($this->model->withLines([$order])[0]);
    }

    public function create()
    {
        $data = $this->request->getJSON(true);
        if (!$this->validateData($data ?? [], ['user_id' => 'required|is_natural_no_zero|is_not_unique[users.id]', 'lines' => 'required', 'lines.*.product_id' => 'required|is_natural_no_zero', 'lines.*.amount' => 'required|is_natural_no_zero'])) {
            return $this->failValidationErrors($this->validator->getErrors());
        }
        $db = db_connect();
        $db->transBegin();
        $id = $this->model->insert(['user_id' => $data['user_id']]);
        $total = 0;
        foreach ($data['lines'] as $line) {
            $price = $this->takeLine($line);
            if ($price === null) {
                $db->transRollback();
                return $this->failResourceExists("Product {$line['product_id']} is sold out");
            }
            $db->table('order_lines')->insert($line + ['order_id' => $id, 'price' => $price]);
            $total += $price * $line['amount'];
        }
        $this->model->update($id, ['total' => $total]);
        $db->transCommit();
        return $this->respondCreated($this->model->withLines([$this->model->select('id, state, total, version')->find($id)])[0]);
    }

    /** A transaction inside of the one of the order. */
    private function takeLine(array $line): ?string
    {
        $db = db_connect();
        $db->transStart();
        $db->table('products')->set('stock', 'stock - ' . $db->escape($line['amount']), false)->where(['id' => $line['product_id'], 'stock >=' => $line['amount']])->update();
        $isTaken = $db->affectedRows() === 1;
        $price = $db->table('products')->select('price')->where('id', $line['product_id'])->get()->getRow('price');
        $db->transComplete();
        return $isTaken ? $price : null;
    }

    public function update($id = null)
    {
        $order = $this->model->find($id);
        if ($order === null) {
            return $this->failNotFound("No order {$id}");
        }
        $data = $this->request->getJSON(true);
        if ((int) $order['version'] !== $data['version']) {
            return $this->fail('Somebody changed it', 409);
        }
        if (!$this->model->update($id, ['state' => $data['state'], 'version' => $data['version'] + 1])) {
            return $this->failValidationErrors($this->model->errors());
        }
        return $this->respondUpdated(['version' => $data['version'] + 1]);
    }

    public function updateSafely($id)
    {
        $data = $this->request->getJSON(true);
        $this->model->where('version', $data['version'])->update($id, ['state' => $data['state'], 'version' => $data['version'] + 1]);
        return $this->model->db->affectedRows() === 1 ? $this->respondUpdated(['version' => $data['version'] + 1]) : $this->fail('Somebody changed it', 409);
    }

    public function delete($id = null)
    {
        $order = $this->model->find($id);
        if ($order === null) {
            return $this->failNotFound("No order {$id}");
        }
        $db = db_connect();
        $db->transStart();
        $this->model->delete($id);
        $this->putBack((int) $id);
        $db->transComplete();
        return $this->respondDeleted(['id' => (int) $id]);
    }

    public function cancelSafely($id)
    {
        $db = db_connect();
        $db->transStart();
        $isMine = $db->query('SELECT id FROM orders WHERE id = ? AND deleted_at IS NULL FOR UPDATE', [$id])->getRow() !== null;
        if ($isMine) {
            $this->model->delete($id);
            $this->putBack((int) $id);
        }
        $db->transComplete();
        return $isMine ? $this->respondDeleted(['id' => (int) $id]) : $this->failNotFound("No order {$id}");
    }

    private function putBack(int $id): void
    {
        $db = db_connect();
        foreach ($db->table('order_lines')->where('order_id', $id)->get()->getResult() as $line) {
            $db->table('products')->where('id', $line->product_id)->increment('stock', (int) $line->amount);
        }
    }

    public function report()
    {
        return $this->respond(cache()->remember('report', 300, static fn () => [
            'paid' => (float) db_connect()->table('orders')->selectSum('total')->where(['state' => 'paid', 'deleted_at' => null])->get()->getRow('total'),
            'in_stock' => (int) db_connect()->table('products')->selectSum('stock')->get()->getRow('stock'),
        ]));
    }
}
