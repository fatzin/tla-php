<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateTickets extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'title' => ['type' => 'VARCHAR', 'constraint' => 100],
            'seats_left' => ['type' => 'INT', 'default' => 0],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
            'deleted_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->createTable('shows');

        $this->forge->addField([
            'id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'show_id' => ['type' => 'INT', 'unsigned' => true],
            'email' => ['type' => 'VARCHAR', 'constraint' => 100],
            'quantity' => ['type' => 'INT'],
            'extras' => ['type' => 'JSON', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addForeignKey('show_id', 'shows', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('tickets');

        $this->forge->addField([
            'code' => ['type' => 'VARCHAR', 'constraint' => 20],
            'email' => ['type' => 'VARCHAR', 'constraint' => 100],
        ]);
        $this->forge->addUniqueKey('code');
        $this->forge->createTable('redeemed_vouchers');
    }

    public function down()
    {
        $this->forge->dropTable('redeemed_vouchers');
        $this->forge->dropTable('tickets');
        $this->forge->dropTable('shows');
    }
}
