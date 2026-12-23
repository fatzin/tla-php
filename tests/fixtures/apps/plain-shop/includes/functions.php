<?php

function e(mixed $text): string
{
    return htmlspecialchars((string) $text, ENT_QUOTES);
}

function current_user(): ?array
{
    global $db;
    static $user = null;
    if ($user === null && isset($_SESSION['user_id'])) {
        $statement = $db->prepare('SELECT id, name, email, credit FROM users WHERE id = ?');
        $statement->bind_param('i', $_SESSION['user_id']);
        $statement->execute();
        $user = $statement->get_result()->fetch_assoc();
    }
    return $user;
}

function need_user(): array
{
    $user = current_user();
    if ($user === null) {
        $_SESSION['back'] = $_SERVER['REQUEST_URI'];
        header('Location: /login.php');
        exit;
    }
    return $user;
}

function token(): string
{
    return $_SESSION['token'] ??= bin2hex(random_bytes(16));
}

function check_token(): void
{
    if (!hash_equals($_SESSION['token'] ?? '', $_POST['token'] ?? '')) {
        http_response_code(419);
        exit('The page has expired');
    }
}

function render(string $template, array $data = []): void
{
    extract($data);
    $title = ucfirst($template);
    include BASE_PATH . '/templates/header.php';
    include BASE_PATH . "/templates/{$template}.php";
}

if (!function_exists('money')) {
    function money(string|float $amount): string
    {
        return '$' . number_format((float) $amount, 2);
    }
}
