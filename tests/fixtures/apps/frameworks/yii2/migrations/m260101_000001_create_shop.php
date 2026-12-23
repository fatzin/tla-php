<?php

use yii\db\Migration;

class m260101_000001_create_shop extends Migration
{
    public function safeUp()
    {
        $this->createTable('{{%products}}', [
            'id' => $this->primaryKey()->unsigned(),
            'name' => $this->string(60)->notNull()->unique(),
            'price' => $this->decimal(8, 2)->notNull()->defaultValue('0.00'),
            'stock' => $this->integer()->notNull()->defaultValue(0),
        ]);
        $this->createTable('{{%sales}}', [
            'id' => $this->primaryKey()->unsigned(),
            'product_id' => $this->integer()->unsigned()->notNull(),
            'sold_at' => $this->dateTime()->null(),
        ]);
        $this->addForeignKey('sale_of', '{{%sales}}', 'product_id', '{{%products}}', 'id');
    }

    public function safeDown()
    {
        $this->dropTable('{{%sales}}');
        $this->dropTable('{{%products}}');
    }
}
