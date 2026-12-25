<?php

declare(strict_types=1);

namespace TlaPhpAnswers;

/**
 * What a program does with a temporary table, one step after the other. mysql/temporary-tables.json and
 * postgres/temporary-tables.json have what each one gave on MySQL 8 and on PostgreSQL 16.
 *
 * @return array<string, \Closure(\PDO): mixed>
 */
function steps(): array
{
    $all = fn (\PDO $db, string $table) => $db->query("SELECT * FROM {$table} ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);
    $make = 'CREATE TEMPORARY TABLE ids (id INT NOT NULL, PRIMARY KEY(id))';
    $drop = fn (\PDO $db) => $db->exec($db->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'DROP TEMPORARY TABLE ids' : 'DROP TABLE ids');
    return [
        'rows' => fn (\PDO $db) => $db->exec("INSERT INTO items (name, stock) VALUES ('ids', 5), ('b', 0), ('c', 7)"),
        'not there' => fn (\PDO $db) => $all($db, 'ids'),
        'made' => fn (\PDO $db) => $db->exec($make),
        'empty' => fn (\PDO $db) => $all($db, 'ids'),
        'made again' => fn (\PDO $db) => $db->exec($make),
        'made if it is not there' => fn (\PDO $db) => $db->exec(str_replace('TABLE', 'TABLE IF NOT EXISTS', $make)),
        'filled' => fn (\PDO $db) => $db->exec('INSERT INTO ids (id) SELECT t0.id FROM items t0 WHERE t0.stock > 0'),
        'shown' => fn (\PDO $db) => $all($db, 'ids'),
        'twice the same' => fn (\PDO $db) => $db->exec('INSERT INTO ids (id) VALUES (1)'),
        'used' => fn (\PDO $db) => $db->exec('UPDATE items SET stock = stock - 1 WHERE (id) IN (SELECT id FROM ids)'),
        'joined' => fn (\PDO $db) => $db->query('SELECT items.name FROM items INNER JOIN ids ON ids.id = items.id ORDER BY items.id')->fetchAll(\PDO::FETCH_COLUMN),
        'a text with its name' => fn (\PDO $db) => $db->query("SELECT stock FROM items WHERE name = 'ids'")->fetchColumn(),
        'changed' => fn (\PDO $db) => $all($db, 'items'),
        'dropped' => $drop,
        'gone' => fn (\PDO $db) => $all($db, 'ids'),
        'begin' => fn (\PDO $db) => $db->beginTransaction(),
        'made inside' => fn (\PDO $db) => $db->exec($make),
        'filled inside' => fn (\PDO $db) => $db->exec('INSERT INTO ids (id) VALUES (9)'),
        'still open' => fn (\PDO $db) => $db->inTransaction(),
        'back' => fn (\PDO $db) => $db->rollBack(),
        'after going back' => fn (\PDO $db) => $all($db, 'ids'),
        'made after that' => fn (\PDO $db) => $db->exec(str_replace('TABLE', 'TABLE IF NOT EXISTS', $make)),
        'begin again' => fn (\PDO $db) => $db->beginTransaction(),
        'filled again' => fn (\PDO $db) => $db->exec('INSERT INTO ids (id) VALUES (4)'),
        'kept' => fn (\PDO $db) => $db->commit(),
        'after the commit' => fn (\PDO $db) => $all($db, 'ids'),
        'dropped at last' => $drop,
        'one that hides another' => fn (\PDO $db) => $db->exec('CREATE TEMPORARY TABLE items (id INT NOT NULL, PRIMARY KEY(id))'),
        'hidden' => fn (\PDO $db) => $all($db, 'items'),
        'not hidden any more' => function (\PDO $db) use ($all) { $db->exec('DROP TABLE items'); return $all($db, 'items'); },
    ];
}
