<?php

namespace App\Models;

use CodeIgniter\Model;

class OrderModel extends Model
{
    protected $table = 'orders';
    protected $allowedFields = ['user_id', 'state', 'total', 'version'];
    protected $useTimestamps = true;
    protected $useSoftDeletes = true;
    protected $validationRules = ['state' => 'if_exist|in_list[open,paid,sent]'];
    protected $afterDelete = ['forgetReport'];
    protected $afterFind = ['castTotal'];

    /** @return list<array<string, mixed>> the orders with who made them and what is in them, in two queries */
    public function withLines(array $orders): array
    {
        if ($orders === []) {
            return [];
        }
        $lines = $this->db->table('order_lines')->select('order_lines.*, products.name')->join('products', 'products.id = order_lines.product_id')->whereIn('order_id', array_column($orders, 'id'))->orderBy('order_lines.id')->get()->getResultArray();
        foreach ($orders as &$order) {
            $order['lines'] = array_values(array_map(static fn (array $line) => ['product' => $line['name'], 'amount' => (int) $line['amount']], array_filter($lines, static fn (array $line) => $line['order_id'] === $order['id'])));
        }
        return $orders;
    }

    protected function castTotal(array $data): array
    {
        $rows = $data['data'] === null ? [] : ($data['singleton'] ? [&$data['data']] : $data['data']);
        foreach ($rows as &$row) {
            if (isset($row['total'])) {
                $row['total'] = (float) $row['total'];
            }
        }
        if (!$data['singleton'] && $data['data'] !== null) {
            $data['data'] = $rows;
        }
        return $data;
    }

    protected function forgetReport(array $data): array
    {
        cache()->delete('report');
        return $data;
    }
}
