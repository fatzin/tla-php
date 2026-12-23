<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Tables for the further checks (not part of the fixture). */
class CreateExtras extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'body' => ['type' => 'VARCHAR', 'constraint' => 100],
            'score' => ['type' => 'INT', 'default' => 0],
            'price' => ['type' => 'DECIMAL', 'constraint' => '10,2', 'null' => true],
            'flag' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'meta' => ['type' => 'JSON', 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
            'deleted_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->createTable('notes');

        $this->forge->addField([
            'id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'slug' => ['type' => 'VARCHAR', 'constraint' => 50],
            'hits' => ['type' => 'INT', 'default' => 0],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('slug');
        $this->forge->createTable('slugs');
    }

    public function down()
    {
        $this->forge->dropTable('slugs');
        $this->forge->dropTable('notes');
    }
}
