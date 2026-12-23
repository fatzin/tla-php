<?php

// What PDO tells of the columns of a result, for whoever turns text into the types of PHP.
require __DIR__ . '/../includes/bootstrap.php';

$db = new PDO("mysql:host={$config['host']};dbname={$config['name']};charset=utf8mb4", $config['user'], $config['password']);
$read = static function (string $sql) use ($db): array {
    $found = $db->query($sql);
    return array_map($found->getColumnMeta(...), range(0, $found->columnCount() - 1));
};
$try = static function (int $column) use ($db): mixed {
    try {
        return $db->query('SELECT id FROM products')->getColumnMeta($column);
    } catch (ValueError $error) {
        return $error->getMessage();
    }
};
header('Content-Type: application/json');
echo json_encode([
    'kinds' => $read('SELECT * FROM kinds'),
    'names' => $read('SELECT r.id, r.coupon_id AS coupon, u.email, created_at FROM redemptions r JOIN users u ON u.id = r.user_id'),
    'optional' => $read('SELECT p.*, r.id AS redemption FROM products p LEFT JOIN redemptions r ON r.id = p.id'),
    'count' => $read('SELECT COUNT(*) AS n, COUNT(name) FROM products'),
    'none' => $try(1),
    'below' => $try(-1),
    'not run' => $db->prepare('SELECT id FROM products')->getColumnMeta(0),
]);
