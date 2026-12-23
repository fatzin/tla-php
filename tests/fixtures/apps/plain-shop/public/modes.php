<?php

// The ways to take rows from PDO.
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/Product.php';

$pdo = new PDO("mysql:host={$config['host']};dbname={$config['name']};charset=utf8mb4", $config['user'], $config['password']);
$find = static fn (string $sql = 'SELECT id, name, price, stock FROM products ORDER BY id') => $pdo->query($sql);
$try = static function (Closure $do) {
    try {
        return $do();
    } catch (Throwable $error) {
        return [$error::class, $error->getCode(), $error->getMessage()];
    }
};
$show = static fn (array $products) => array_map(static fn (Product $product) => $product->show(), $products);
$both = 'SELECT p.stock > 1 AS many, q.id, p.name FROM products p JOIN products q ORDER BY p.id, q.id';
$groups = [];
foreach (['assoc' => PDO::FETCH_ASSOC, 'num' => PDO::FETCH_NUM, 'both' => PDO::FETCH_BOTH, 'object' => PDO::FETCH_OBJ, 'column' => PDO::FETCH_COLUMN] as $name => $mode) {
    $groups[$name] = ['group' => $find($both)->fetchAll(PDO::FETCH_GROUP | $mode), 'unique' => $find($both)->fetchAll(PDO::FETCH_UNIQUE | $mode)];
}
$statement = $find();
$statement->bindColumn('name', $bound);
$statement->bindColumn(1, $id, PDO::PARAM_STR);
$statement->bindColumn('stock', $stock, PDO::PARAM_BOOL);
$rows = [];
while ($statement->fetch(PDO::FETCH_BOUND)) {
    $rows[] = [$id, $bound, $stock];
}
$into = new stdClass();
$statement = $find();
$statement->setFetchMode(PDO::FETCH_INTO, $into);
$isSame = $statement->fetch() === $into;
$statement = $find();
$statement->setFetchMode(PDO::FETCH_CLASS, Product::class, ['loop']);
$loop = [];
foreach ($statement as $key => $product) {
    $loop[$key] = $product->show();
}
$columns = $find();
$columns->setFetchMode(PDO::FETCH_COLUMN, 1);

header('Content-Type: application/json');
echo json_encode([
    'groups' => $groups,
    'group of the second' => $find()->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_COLUMN, 2),
    'objects by key' => array_map($show, $find('SELECT stock, id, name FROM products ORDER BY id')->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_CLASS, Product::class)),
    'pairs' => $find('SELECT name, stock FROM products ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR),
    'one pair' => $find('SELECT name, stock FROM products ORDER BY id')->fetch(PDO::FETCH_KEY_PAIR),
    'no pair' => $try(fn () => $find()->fetchAll(PDO::FETCH_KEY_PAIR)),
    'class' => $show($find()->fetchAll(PDO::FETCH_CLASS, Product::class)),
    'class with values' => $show($find()->fetchAll(PDO::FETCH_CLASS, Product::class, ['given', 'both'])),
    'class later' => $show($find()->fetchAll(PDO::FETCH_CLASS | PDO::FETCH_PROPS_LATE, Product::class, ['given'])),
    'fetchObject' => $find()->fetchObject(Product::class, ['one'])->show(),
    'fetchObject without a class' => $find()->fetchObject(),
    'more columns' => $show($find('SELECT id, name, stock * 2 AS twice FROM products WHERE id = 1')->fetchAll(PDO::FETCH_CLASS, Product::class)),
    'function' => $find()->fetchAll(PDO::FETCH_FUNC, fn ($id, $name, $price, $stock) => "{$id}: {$name}, {$price}, {$stock}"),
    'into' => [$isSame, $into],
    'loop' => $loop,
    'columns' => $columns->fetchAll(),
    'column' => $find()->fetchAll(PDO::FETCH_COLUMN, 3),
    'no column' => $try(fn () => $find()->fetchColumn(9)),
    'no column of all' => $try(fn () => $find()->fetchAll(PDO::FETCH_COLUMN, 9)),
    'nothing' => [$find('SELECT id FROM products WHERE id = 0')->fetchObject(), $find('SELECT id FROM products WHERE id = 0')->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_ASSOC), $find('SELECT id FROM products WHERE id = 0')->fetchColumn()],
    'bound' => $rows,
    'same names' => [$find('SELECT p.id, q.id, p.id + 5 FROM products p JOIN products q ON q.id = p.id + 1 ORDER BY p.id')->fetchAll(PDO::FETCH_NUM), $find('SELECT p.id, q.id FROM products p JOIN products q ON q.id = p.id + 1 ORDER BY p.id')->fetchAll(PDO::FETCH_NAMED), $find('SELECT p.id, q.id FROM products p JOIN products q ON q.id = p.id + 1 ORDER BY p.id')->fetchAll(PDO::FETCH_ASSOC)],
    'bad type' => $try(fn () => $find("SELECT 'x' AS id")->fetchObject(Product::class)),
    'left' => $try(function () use ($find) { $s = $find(); $s->fetch(); return [$s->fetchAll(PDO::FETCH_NUM), $s->fetch(), $s->fetchAll(), $s->rowCount(), $s->columnCount()]; }),
], JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION);
