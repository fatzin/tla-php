<?php

declare(strict_types=1);

use Migrations\BaseMigration;

class CreateOrders extends BaseMigration
{
    public function change(): void
    {
        $this->table('users')
            ->addColumn('email', 'string', ['limit' => 120, 'null' => false])
            ->addColumn('name', 'string', ['limit' => 60, 'null' => false])
            ->addColumn('password', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null])
            ->addIndex(['email'], ['unique' => true, 'name' => 'one_email'])
            ->create();
        $this->table('orders')
            ->addColumn('user_id', 'integer', ['null' => false])
            ->addColumn('state', 'string', ['limit' => 20, 'null' => false, 'default' => 'open'])
            ->addColumn('total', 'decimal', ['precision' => 8, 'scale' => 2, 'null' => false, 'default' => '0.00'])
            ->addColumn('version', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('deleted_at', 'datetime', ['null' => true, 'default' => null])
            ->addForeignKey('user_id', 'users', 'id', ['constraint' => 'order_of'])
            ->create();
        $this->table('order_lines')
            ->addColumn('order_id', 'integer', ['null' => false])
            ->addColumn('product_id', 'integer', ['null' => false])
            ->addColumn('amount', 'integer', ['null' => false])
            ->addColumn('price', 'decimal', ['precision' => 8, 'scale' => 2, 'null' => false])
            ->addIndex(['order_id', 'product_id'], ['unique' => true, 'name' => 'one_line'])
            ->addForeignKey('order_id', 'orders', 'id', ['constraint' => 'line_of'])
            ->addForeignKey('product_id', 'products', 'id', ['constraint' => 'line_with'])
            ->create();
    }
}
