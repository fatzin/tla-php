<?php

// Products by page, with a search and an order that the visitor chooses.
require __DIR__ . '/../includes/bootstrap.php';

$size = 2;
$page = max(1, filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT, ['options' => ['default' => 1]]));
$search = '%' . addcslashes($_GET['q'] ?? '', '%_\\') . '%';
$order = ['name' => 'name', 'cheap' => 'price, id'][$_GET['by'] ?? 'name'] ?? 'name';
$statement = $db->prepare('SELECT COUNT(*) AS total, MIN(price) AS least FROM products WHERE name LIKE ?');
$statement->execute([$search]);
[$total, $least] = $statement->get_result()->fetch_row();
$statement = $db->prepare("SELECT name, price FROM products WHERE name LIKE ? ORDER BY {$order} LIMIT ? OFFSET ?");
$offset = ($page - 1) * $size;
$statement->bind_param('sii', $search, $size, $offset);
$statement->execute();
$messages = $_SESSION['flash'] ?? [];
unset($_SESSION['flash']);
render('list', ['products' => $statement->get_result()->fetch_all(MYSQLI_ASSOC), 'total' => $total, 'least' => $least, 'messages' => $messages, 'pages' => (int) ceil($total / $size), 'page' => $page]);
