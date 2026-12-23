<?php

declare(strict_types=1);

namespace App\Migration;

use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;
use Yiisoft\Db\Schema\Column\ColumnBuilder;

/** Tables of the checks of step 4 (not of the fixture). */
final class M240102000000Checks implements RevertibleMigrationInterface
{
    public function up(MigrationBuilder $b): void
    {
        $b->createTable('item', [
            'id' => ColumnBuilder::primaryKey(),
            'name' => ColumnBuilder::string(20)->notNull(),
            'qty' => ColumnBuilder::integer()->notNull()->defaultValue(0),
            'flag' => ColumnBuilder::boolean()->notNull()->defaultValue(false),
            'ratio' => ColumnBuilder::float(),
            'price' => ColumnBuilder::decimal(10, 2),
            'note' => ColumnBuilder::text(),
            'born' => ColumnBuilder::date(),
            'at' => ColumnBuilder::datetime(),
            'data' => ColumnBuilder::json(),
            'big' => ColumnBuilder::bigint(),
            'version' => ColumnBuilder::bigint()->notNull()->defaultValue(0),
        ]);
    }

    public function down(MigrationBuilder $b): void
    {
        $b->dropTable('item');
    }
}
