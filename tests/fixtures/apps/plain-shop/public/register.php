<?php

require __DIR__ . '/../includes/bootstrap.php';

$errors = [];
$given = filter_input_array(INPUT_POST, ['name' => FILTER_UNSAFE_RAW, 'email' => FILTER_VALIDATE_EMAIL, 'password' => FILTER_UNSAFE_RAW]) ?? [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_token();
    $name = trim((string) ($given['name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 100) {
        $errors['name'] = 'Your name, please';
    }
    if (!is_string($given['email'] ?? null)) {
        $errors['email'] = 'This is no address';
    }
    if (strlen($given['password'] ?? '') < 8) {
        $errors['password'] = 'At least 8 characters';
    }
    if ($errors === []) {
        $hash = password_hash($given['password'], PASSWORD_BCRYPT, ['cost' => 4]);
        if (strlen($hash) !== 60 || password_get_info($hash)['algoName'] !== 'bcrypt' || password_needs_rehash($hash, PASSWORD_BCRYPT, ['cost' => 4]) || !password_verify($given['password'], $hash)) {
            throw new LogicException('This is no hash');
        }
        try {
            $statement = $db->prepare('INSERT INTO users (name, email, password) VALUES (?, ?, ?)');
            $statement->execute([$name, $given['email'], $hash]);
            $_SESSION['flash'][] = "Welcome, {$name}, you are number {$db->insert_id}";
            header('Location: /list.php', true, 303);
            exit;
        } catch (mysqli_sql_exception $error) {
            if ($error->getCode() !== 1062) {
                throw $error;
            }
            $errors['email'] = "Somebody has {$given['email']} already";
        }
    }
    http_response_code(422);
}
render('register', ['errors' => $errors, 'given' => $_POST]);
