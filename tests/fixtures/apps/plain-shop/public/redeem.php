<?php

require __DIR__ . '/../includes/bootstrap.php';

$user = need_user();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST', true, 405);
    exit;
}
try {
    $amount = (new Coupons($db))->redeem($user['id'], $_POST['code'] ?? '');
    echo 'You got ' . money($amount);
} catch (DomainException $error) {
    http_response_code(409);
    echo e($error->getMessage());
}
