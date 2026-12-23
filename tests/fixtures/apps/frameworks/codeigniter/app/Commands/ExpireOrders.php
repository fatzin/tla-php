<?php

namespace App\Commands;

use App\Models\OrderModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class ExpireOrders extends BaseCommand
{
    protected $group = 'Shop';
    protected $name = 'orders:expire';
    protected $description = 'Cancels the open orders that are older than a day.';
    protected $usage = 'orders:expire <day> [--dry-run]';
    protected $arguments = ['day' => 'Those before this day'];
    protected $options = ['--dry-run' => 'Only says which'];

    public function run(array $params)
    {
        if (!isset($params[0])) {
            CLI::error('Which day?');
            return EXIT_USER_INPUT;
        }
        $orders = model(OrderModel::class);
        foreach ($orders->where('state', 'open')->where('created_at <', $params[0])->findAll() as $order) {
            if (CLI::getOption('dry-run') === null) {
                $orders->delete($order['id']);
            }
            CLI::write("Order {$order['id']} of {$order['total']} expired", 'green');
        }
        return EXIT_SUCCESS;
    }
}
