<?php

require __DIR__ . '/../includes/bootstrap.php';

$user = need_user();
$_SESSION['visits'] = ($_SESSION['visits'] ?? 0) + 1;
header('Content-Type: application/json');
echo json_encode(['name' => $user['name'], 'credit' => money($user['credit']), 'visits' => $_SESSION['visits'], 'last' => $_COOKIE['last_email'] ?? null, 'token' => strlen(token())]);
