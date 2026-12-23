<?php

declare(strict_types=1);

namespace Shop;

/** The session of PHP, which starts when it is needed. */
class Session
{
    private function start(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
            session_start();
        }
    }

    public function get(string $name): mixed
    {
        $this->start();
        return $_SESSION[$name] ?? null;
    }

    public function logIn(int $user): void
    {
        $this->start();
        session_regenerate_id(true);
        $_SESSION['user'] = $user;
    }

    public function logOut(): void
    {
        $this->start();
        session_unset();
        session_destroy();
    }

    public function flash(string $message): void
    {
        $this->start();
        $_SESSION['messages'][] = $message;
    }

    /** @return list<string> */
    public function takeMessages(): array
    {
        $messages = $this->get('messages') ?? [];
        unset($_SESSION['messages']);
        return $messages;
    }

    public function getToken(): string
    {
        $token = $this->get('token');
        return $token ?? $_SESSION['token'] = hash('sha256', random_bytes(32));
    }
}
