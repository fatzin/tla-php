<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class CreateWarehouse extends BaseMigration
{
    public function change(): void
    {
        $this->table('customers')
            ->addColumn('email', 'string', ['limit' => 100])
            ->addColumn('credit', 'integer', ['default' => 0])
            ->addColumn('active', 'boolean', ['default' => true])
            ->addIndex(['email'], ['unique' => true])
            ->create();

        $this->table('products')
            ->addColumn('name', 'string', ['limit' => 100])
            ->addColumn('stock', 'integer', ['default' => 0])
            ->addColumn('price', 'decimal', ['precision' => 10, 'scale' => 2, 'default' => 0])
            ->create();

        $this->table('orders')
            ->addColumn('customer_id', 'integer')
            ->addColumn('status', 'string', ['limit' => 20, 'default' => 'new'])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addColumn('modified', 'datetime', ['null' => true])
            ->addForeignKey('customer_id', 'customers', 'id', ['delete' => 'CASCADE'])
            ->create();

        $this->table('order_items')
            ->addColumn('order_id', 'integer')
            ->addColumn('product_id', 'integer')
            ->addColumn('quantity', 'integer')
            ->addForeignKey('order_id', 'orders', 'id', ['delete' => 'CASCADE'])
            ->addForeignKey('product_id', 'products', 'id')
            ->create();

        $this->table('tags')->addColumn('name', 'string')->create();
        $this->table('products_tags', ['id' => false, 'primary_key' => ['product_id', 'tag_id']])
            ->addColumn('product_id', 'integer')
            ->addColumn('tag_id', 'integer')
            ->create();
    }
}
