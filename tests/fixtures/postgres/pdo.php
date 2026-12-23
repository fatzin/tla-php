<?php

declare(strict_types=1);

namespace TlaPhpAnswers;

/**
 * What a program does with PDO, one step after the other. pdo.json has what each one gave on PostgreSQL 16.
 *
 * @return array<string, \Closure(\PDO): mixed>
 */
function steps(): array
{
    return [
        'driver' => fn (\PDO $db) => $db->getAttribute(\PDO::ATTR_DRIVER_NAME),
        'no id yet' => fn (\PDO $db) => $db->lastInsertId(),
        'insert' => fn (\PDO $db) => $db->exec("INSERT INTO items (name, stock, on_sale, price) VALUES ('a', 5, true, 1.5), ('b', 0, false, 2)"),
        'last id' => fn (\PDO $db) => $db->lastInsertId(),
        'types' => fn (\PDO $db) => $db->query('SELECT * FROM items ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC),
        'returning' => function (\PDO $db) { $s = $db->prepare('INSERT INTO items (name, stock) VALUES (?, ?) RETURNING id, on_sale'); $s->execute(['c', 7]); return [$s->fetch(\PDO::FETCH_ASSOC), $s->rowCount(), $db->lastInsertId()]; },
        'quoted names' => fn (\PDO $db) => $db->query('SELECT "name" FROM "items" WHERE "stock" > 4 ORDER BY "id"')->fetchAll(\PDO::FETCH_COLUMN),
        'quote' => fn (\PDO $db) => $db->quote("it's a \\ \"b\""),
        'true as text' => function (\PDO $db) { $s = $db->prepare('SELECT name FROM items WHERE on_sale = ?'); $s->execute([true]); return $s->fetchAll(\PDO::FETCH_COLUMN); },
        'false as text' => function (\PDO $db) { $s = $db->prepare('SELECT name FROM items WHERE on_sale = ?'); $s->execute([false]); return $s->fetchAll(\PDO::FETCH_COLUMN); },
        'false as it is' => function (\PDO $db) { $s = $db->prepare('SELECT name FROM items WHERE on_sale = :sale'); $s->bindValue('sale', false, \PDO::PARAM_BOOL); $s->execute(); return $s->fetchAll(\PDO::FETCH_COLUMN); },
        'text for a number' => function (\PDO $db) { $s = $db->prepare('SELECT name FROM items WHERE stock = ?'); $s->execute(['x']); return $s->fetchAll(\PDO::FETCH_COLUMN); },
        'duplicate' => fn (\PDO $db) => $db->exec("INSERT INTO items (name, stock) VALUES ('a', 1)"),
        'upsert' => fn (\PDO $db) => $db->query("INSERT INTO items (name, stock) VALUES ('a', 1) ON CONFLICT (name) DO UPDATE SET stock = items.stock + excluded.stock RETURNING stock")->fetchColumn(),
        'update returning' => fn (\PDO $db) => $db->query('UPDATE items SET stock = stock - 1 WHERE id = 1 AND stock > 0 RETURNING stock')->fetchAll(\PDO::FETCH_ASSOC),
        'same value counts' => fn (\PDO $db) => $db->exec('UPDATE items SET stock = stock WHERE id = 1'),
        'limit as text' => function (\PDO $db) { $s = $db->prepare('SELECT id FROM items ORDER BY id LIMIT ?'); $s->execute(['2']); return $s->fetchAll(\PDO::FETCH_COLUMN); },
        'begin' => fn (\PDO $db) => $db->beginTransaction(),
        'begin again' => fn (\PDO $db) => $db->beginTransaction(),
        'in a transaction' => fn (\PDO $db) => $db->exec('UPDATE items SET stock = 99 WHERE id = 2'),
        'an error' => fn (\PDO $db) => $db->exec('INSERT INTO items (name) VALUES (NULL)'),
        'after it' => fn (\PDO $db) => $db->query('SELECT 1')->fetchColumn(),
        'still open' => fn (\PDO $db) => $db->inTransaction(),
        'commit' => fn (\PDO $db) => $db->commit(),
        'nothing was kept' => fn (\PDO $db) => $db->query('SELECT stock FROM items WHERE id = 2')->fetchColumn(),
        'closed' => fn (\PDO $db) => $db->inTransaction(),
        'sum' => fn (\PDO $db) => $db->query('SELECT SUM(stock), SUM(price) AS price, AVG(stock) AS mean, COUNT(*) FROM items')->fetch(\PDO::FETCH_ASSOC),
        'a table that is not there' => fn (\PDO $db) => $db->query('SELECT * FROM nothing')->fetchAll(),
        'mysql' => fn (\PDO $db) => $db->exec('INSERT IGNORE INTO items (name, stock) VALUES (\'a\', 1)'),
        'backquotes' => fn (\PDO $db) => $db->query('SELECT `id` FROM items')->fetchAll(),
        'two of one name' => function (\PDO $db) { $sql = "SELECT a.id, a.on_sale, b.on_sale, b.id, b.* FROM items a JOIN items b ON b.name = 'b' WHERE a.name = 'a'"; return [$db->query($sql)->fetchAll(\PDO::FETCH_NUM), $db->query($sql)->fetch(\PDO::FETCH_NAMED), $db->query($sql)->fetch(\PDO::FETCH_ASSOC)]; },
        'groups' => fn (\PDO $db) => [$db->query("SELECT on_sale, name FROM items WHERE name IN ('a', 'b') ORDER BY name")->fetchAll(\PDO::FETCH_GROUP | \PDO::FETCH_COLUMN), $db->query("SELECT on_sale, name FROM items WHERE name IN ('a', 'b') ORDER BY name")->fetchAll(\PDO::FETCH_KEY_PAIR)],
    ];
}
