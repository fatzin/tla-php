<?php

declare(strict_types=1);

namespace App\Migration;

use Yiisoft\Db\Constant\IndexType;
use Yiisoft\Db\Constant\ReferentialAction;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;
use Yiisoft\Db\Schema\Column\ColumnBuilder;

final class M240101000000CreateLedger implements RevertibleMigrationInterface
{
    public function up(MigrationBuilder $b): void
    {
        $b->createTable('account', [
            'id' => ColumnBuilder::primaryKey(),
            'owner' => ColumnBuilder::string()->notNull(),
            'balance' => ColumnBuilder::integer()->notNull()->defaultValue(0),
            'opened_at' => ColumnBuilder::datetime(),
            'version' => ColumnBuilder::bigint()->notNull()->defaultValue(0),
        ]);
        $b->createIndex('account', 'idx-account-owner', 'owner', IndexType::UNIQUE);
        $b->createTable('entry', [
            'id' => ColumnBuilder::primaryKey(),
            'account_id' => ColumnBuilder::integer()->notNull(),
            'amount' => ColumnBuilder::integer()->notNull(),
            'request' => ColumnBuilder::string(64),
        ]);
        $b->addForeignKey('entry', 'fk-entry-account', 'account_id', 'account', 'id', ReferentialAction::CASCADE);
        $b->createTable('label', ['id' => ColumnBuilder::primaryKey(), 'name' => ColumnBuilder::string()->notNull()]);
        $b->createTable('account_label', ['account_id' => ColumnBuilder::integer(), 'label_id' => ColumnBuilder::integer(), 'PRIMARY KEY (account_id, label_id)']);
    }

    public function down(MigrationBuilder $b): void
    {
        $b->dropTable('account_label');
        $b->dropTable('label');
        $b->dropTable('entry');
        $b->dropTable('account');
    }
}
