<?php

require __DIR__ . '/../includes/bootstrap.php';

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $statement = $db->prepare('SELECT id, password FROM users WHERE email = ?');
    $statement->bind_param('s', $_POST['email']);
    $statement->execute();
    $statement->bind_result($id, $password);
    if ($statement->fetch() && password_verify($_POST['password'] ?? '', $password)) {
        session_regenerate_id(true);
        $_SESSION['user_id'] = $id;
        setcookie('last_email', $_POST['email'], ['expires' => time() + 86400, 'path' => '/', 'httponly' => true]);
        header('Location: ' . ($_SESSION['back'] ?? '/'));
        unset($_SESSION['back']);
        exit;
    }
    http_response_code(401);
    $error = 'Wrong e-mail or password';
}
render('login', ['error' => $error]);
