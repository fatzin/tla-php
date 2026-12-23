<?php

declare(strict_types=1);

use Migrations\BaseMigration;

class CreateShop extends BaseMigration
{
    public function change(): void
    {
        $this->table('products')
            ->addColumn('name', 'string', ['limit' => 60, 'null' => false])
            ->addColumn('price', 'decimal', ['precision' => 8, 'scale' => 2, 'null' => false, 'default' => '0.00'])
            ->addColumn('stock', 'integer', ['null' => false, 'default' => 0])
            ->addIndex(['name'], ['unique' => true, 'name' => 'one_name'])
            ->create();
        $this->table('sales')
            ->addColumn('product_id', 'integer', ['null' => false])
            ->addColumn('sold_at', 'datetime', ['null' => true, 'default' => null])
            ->addForeignKey('product_id', 'products', 'id', ['constraint' => 'sale_of'])
            ->create();
    }
}
