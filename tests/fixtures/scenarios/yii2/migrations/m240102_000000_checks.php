<?php

use yii\db\Migration;

/** Tables of the checks of step 4 (not of the fixture). */
class m240102_000000_checks extends Migration
{
    public function safeUp()
    {
        $this->createTable('{{%item}}', [
            'id' => $this->primaryKey(),
            'name' => $this->string(20)->notNull(),
            'qty' => $this->integer()->notNull()->defaultValue(0),
            'stock' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'flag' => $this->boolean()->notNull()->defaultValue(false),
            'ratio' => $this->float(),
            'price' => $this->decimal(10, 2)->defaultValue(null),
            'note' => $this->text(),
            'born' => $this->date(),
            'at' => $this->dateTime(),
            'data' => $this->json(),
            'big' => $this->bigInteger(),
            'version' => $this->bigInteger()->notNull()->defaultValue(0),
        ]);
    }

    public function safeDown()
    {
        $this->dropTable('{{%item}}');
    }
}
