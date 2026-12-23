<?php

use yii\db\Migration;

class m240101_000000_create_school extends Migration
{
    public function safeUp()
    {
        $this->createTable('{{%course}}', [
            'id' => $this->primaryKey(),
            'title' => $this->string(100)->notNull(),
            'seats' => $this->integer()->unsigned()->notNull(),
            'enrolled' => $this->integer()->notNull()->defaultValue(0),
            'price' => $this->decimal(10, 2)->notNull()->defaultValue('0.00'),
            'version' => $this->bigInteger()->notNull()->defaultValue(0),
        ]);
        $this->createTable('{{%student}}', [
            'id' => $this->primaryKey(),
            'email' => $this->string()->notNull()->unique(),
            'created_at' => $this->integer(),
            'updated_at' => $this->integer(),
        ]);
        $this->createTable('{{%enrollment}}', [
            'id' => $this->primaryKey(),
            'course_id' => $this->integer()->notNull(),
            'student_id' => $this->integer()->notNull(),
            'status' => "string(20) NOT NULL DEFAULT 'pending'",
        ]);
        $this->addForeignKey('fk-enrollment-course', '{{%enrollment}}', 'course_id', '{{%course}}', 'id', 'CASCADE');
        $this->addForeignKey('fk-enrollment-student', '{{%enrollment}}', 'student_id', '{{%student}}', 'id', 'CASCADE');
        $this->createTable('{{%tag}}', ['id' => $this->primaryKey(), 'name' => $this->string()->notNull()]);
        $this->createTable('{{%course_tag}}', ['course_id' => $this->integer(), 'tag_id' => $this->integer(), 'PRIMARY KEY(course_id, tag_id)']);
    }

    public function safeDown()
    {
        $this->dropTable('{{%course_tag}}');
        $this->dropTable('{{%tag}}');
        $this->dropTable('{{%enrollment}}');
        $this->dropTable('{{%student}}');
        $this->dropTable('{{%course}}');
    }
}
