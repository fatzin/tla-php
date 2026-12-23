<?php

use yii\db\Migration;

class m260102_000001_create_orders extends Migration
{
    public function safeUp()
    {
        $this->createTable('{{%users}}', [
            'id' => $this->primaryKey()->unsigned(),
            'email' => $this->string(120)->notNull()->unique(),
            'name' => $this->string(60)->notNull(),
            'password' => $this->string()->notNull(),
            'created_at' => $this->dateTime()->null(),
        ]);
        $this->createTable('{{%orders}}', [
            'id' => $this->primaryKey()->unsigned(),
            'user_id' => $this->integer()->unsigned()->notNull(),
            'state' => $this->string(20)->notNull()->defaultValue('open'),
            'total' => $this->decimal(8, 2)->notNull()->defaultValue('0.00'),
            'version' => $this->integer()->notNull()->defaultValue(1),
            'created_at' => $this->dateTime()->null(),
            'updated_at' => $this->dateTime()->null(),
            'deleted_at' => $this->dateTime()->null(),
        ]);
        $this->addForeignKey('order_of', '{{%orders}}', 'user_id', '{{%users}}', 'id');
        $this->createTable('{{%order_lines}}', [
            'id' => $this->primaryKey()->unsigned(),
            'order_id' => $this->integer()->unsigned()->notNull(),
            'product_id' => $this->integer()->unsigned()->notNull(),
            'amount' => $this->integer()->notNull(),
            'price' => $this->decimal(8, 2)->notNull(),
        ]);
        $this->createIndex('one_line', '{{%order_lines}}', ['order_id', 'product_id'], true);
        $this->addForeignKey('line_of', '{{%order_lines}}', 'order_id', '{{%orders}}', 'id');
        $this->addForeignKey('line_with', '{{%order_lines}}', 'product_id', '{{%products}}', 'id');
    }

    public function safeDown()
    {
        foreach (['order_lines', 'orders', 'users'] as $table) {
            $this->dropTable("{{%{$table}}}");
        }
    }
}
