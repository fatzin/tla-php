<?php

declare(strict_types=1);

namespace App\Shop;

/** The session of PHP. A message in it is shown once. */
final class Session
{
    public function start(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax', 'use_strict_mode' => true]);
        }
    }

    public function get(string $name): mixed
    {
        return $_SESSION[$name] ?? null;
    }

    public function logIn(int $user): void
    {
        session_regenerate_id(true);
        $_SESSION = ['user' => $user, 'token' => bin2hex(random_bytes(16))] + $_SESSION;
    }

    public function logOut(): void
    {
        $_SESSION = [];
        session_destroy();
        setcookie(session_name(), '', ['expires' => 1, 'path' => '/']);
    }

    public function flash(string $kind, string $text): void
    {
        $_SESSION['flash'][$kind][] = $text;
    }

    /** @return array<string, list<string>> */
    public function takeMessages(): array
    {
        $messages = $_SESSION['flash'] ?? [];
        unset($_SESSION['flash']);
        return $messages;
    }

    public function getToken(): string
    {
        return $_SESSION['token'] ??= bin2hex(random_bytes(16));
    }
}
