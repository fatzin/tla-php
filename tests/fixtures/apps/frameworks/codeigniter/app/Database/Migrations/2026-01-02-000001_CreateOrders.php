<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use CodeIgniter\Database\RawSql;

class CreateOrders extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'email' => ['type' => 'VARCHAR', 'constraint' => 120],
            'name' => ['type' => 'VARCHAR', 'constraint' => 60],
            'password' => ['type' => 'VARCHAR', 'constraint' => 255],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
        ])->addPrimaryKey('id')->addUniqueKey('email', 'one_email')->createTable('users');
        $this->forge->addField([
            'id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'user_id' => ['type' => 'INT', 'unsigned' => true],
            'state' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'open'],
            'total' => ['type' => 'DECIMAL', 'constraint' => '8,2', 'default' => new RawSql('0.00')],
            'version' => ['type' => 'INT', 'default' => 1],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
            'deleted_at' => ['type' => 'DATETIME', 'null' => true],
        ])->addPrimaryKey('id')->addForeignKey('user_id', 'users', 'id', '', '', 'order_of')->createTable('orders');
        $this->forge->addField([
            'id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'order_id' => ['type' => 'INT', 'unsigned' => true],
            'product_id' => ['type' => 'INT', 'unsigned' => true],
            'amount' => ['type' => 'INT'],
            'price' => ['type' => 'DECIMAL', 'constraint' => '8,2'],
        ])->addPrimaryKey('id')->addUniqueKey(['order_id', 'product_id'], 'one_line')
            ->addForeignKey('order_id', 'orders', 'id', '', '', 'line_of')->addForeignKey('product_id', 'products', 'id', '', '', 'line_with')->createTable('order_lines');
    }

    public function down()
    {
        array_map($this->forge->dropTable(...), ['order_lines', 'orders', 'users']);
    }
}
