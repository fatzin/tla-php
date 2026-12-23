<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\TestCase;
use TlaPhp\Php\Run\World\Describe;

/** A statement in a report is for reading, unless it is asked for exactly. */
final class DescribeTest extends TestCase
{
    public function testNamesOnlyTheFirstOfManyTables(): void
    {
        $joins = array_map(static fn (int $i) => ['left', ["t{$i}", "t{$i}"], ['op', '=', ['col', "t{$i}.id"], ['col', 'orders.id']]], range(1, 6));
        $select = ['kind' => 'select', 'columns' => [[['col', 'orders.id'], null]], 'from' => ['orders', 'orders'], 'joins' => $joins, 'where' => ['op', '=', ['col', 'orders.id'], ['val', 7]]];

        self::assertSame(
            'select orders.id from orders left join t1 on t1.id = orders.id left join t2 on t2.id = orders.id left join t3 on t3.id = orders.id join ... 3 more tables where orders.id = 7',
            Describe::statement($select),
        );
        self::assertStringContainsString('left join t6 on t6.id = orders.id where', Describe::statement($select, true));
        self::assertStringNotContainsString('more tables', Describe::statement(['joins' => array_slice($joins, 0, 4)] + $select));
    }
}
