<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use TlaPhp\Php\Run\World\Database;
use TlaPhp\Php\Run\World\DatabaseFailure;
use TlaPhp\Php\Run\World\Sql;

/** Three tables with JSON in one of them, and what a real database answered to statements about them, in fixtures/<database>/documents.json. */
trait ShopTables
{
    private function checkDocuments(Database $database, string $name): void
    {
        $column = static fn (string $type, array $more): array => $more + ['type' => $type, 'nullable' => true, 'default' => null, 'unsigned' => false, 'scale' => 2];
        [$int, $text, $json] = [$column('int', ['size' => 4]), $column('string', ['size' => 20]), $column('string', ['isJson' => true])];
        $database->declare('items', ['id' => $int, 'order_id' => $int, 'n' => $int]);
        $database->declare('orders', ['id' => $int, 'shop_id' => $int, 'total' => $int, 'state' => $text, 'data' => $json]);
        $database->declare('shops', ['id' => $int, 'name' => $text, 'sold' => $int]);
        foreach ([
            "INSERT INTO shops (id, name, sold) VALUES (1, 'north', 0), (2, 'south', 5)",
            "INSERT INTO orders (id, shop_id, total, state, data) VALUES (1, 1, 10, 'new', '{\"b\": {\"c\": [1, 2.5, \"x\"]}, \"a\": \"yes\", \"on\": true, \"none\": null, \"n\": 7}'), (2, 1, 20, 'paid', '[1, {\"k\": 2}, 3]'), (3, 2, 30, 'new', NULL), (4, 9, 40, 'new', '{}')",
            'INSERT INTO items (id, order_id, n) VALUES (1, 1, 2), (2, 1, 3), (3, 2, 4), (4, 7, 9)',
        ] as $sql) {
            $database->run(1, Sql::parse($sql));
        }
        $answers = json_decode((string) file_get_contents(__DIR__ . "/../fixtures/{$name}/documents.json"), true, flags: JSON_THROW_ON_ERROR);
        self::assertGreaterThan(25, count($answers));
        foreach ($answers as [$sql, $expected]) {
            try {
                $answer = $database->run(1, Sql::parse($sql));
                $answer = isset($answer['ids']) ? $answer['rows'] ?? $answer['count'] : $answer;
            } catch (DatabaseFailure $failure) {
                $answer = $database->refuse(1, $failure)->getMessage();
            }
            self::assertSame($expected, $answer, $sql);
        }
    }
}
