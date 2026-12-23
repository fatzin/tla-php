<?php

// A small API with routes of its own, on PDO.
require __DIR__ . '/../includes/config.php';
header('Content-Type: application/json');

$pdo = new PDO('mysql:host=' . (getenv('DB_HOST') ?: 'db') . ';dbname=app', getenv('DB_USER') ?: 'app', getenv('DB_PASSWORD') ?: 'app', [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$path = explode('/', trim($_SERVER['PATH_INFO'] ?? '', '/'));
$input = json_decode(file_get_contents('php://input'), true) ?? [];

function answer(mixed $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

register_shutdown_function(function () use ($pdo): void {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
});

if ($path[0] !== 'products') {
    answer(['error' => 'not found'], 404);
}
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $statement = $pdo->prepare('SELECT id, name, price, stock FROM products WHERE price <= :most ORDER BY id');
    $statement->execute(['most' => $_GET['most'] ?? 1000]);
    answer($statement->fetchAll());
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($path[2] ?? '') === 'buy') {
    $pdo->beginTransaction();
    $statement = $pdo->prepare('SELECT * FROM products WHERE id = ? FOR UPDATE');
    $statement->execute([$path[1]]);
    $product = $statement->fetch();
    $count = $input['count'] ?? 1;
    if ($product === false) {
        answer(['error' => 'no product'], 404);
    }
    if ($product['stock'] < $count) {
        answer(['error' => 'sold out', 'left' => $product['stock']], 409);
    }
    $pdo->prepare('UPDATE products SET stock = stock - ? WHERE id = ?')->execute([$count, $path[1]]);
    $pdo->commit();
    answer(['left' => $product['stock'] - $count], 201);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $pdo->prepare('INSERT INTO products (name, price, stock) VALUES (?, ?, ?)')->execute([$input['name'], $input['price'], $input['stock'] ?? 0]);
    } catch (PDOException $error) {
        answer(['error' => $error->getCode(), 'number' => $error->errorInfo[1]], 422);
    }
    answer(['id' => $pdo->lastInsertId()], 201);
}
answer(['error' => 'method'], 405);
