<?php

declare(strict_types=1);

namespace App\Shop;

use PDO;
use PDOException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteContext;

final class Users
{
    public function __construct(private readonly PDO $db, private readonly Session $session)
    {
    }

    public function register(Request $request, Response $response): Response
    {
        $data = array_map(trim(...), array_filter((array) $request->getParsedBody(), is_string(...))) + ['name' => '', 'email' => '', 'password' => ''];
        $errors = array_filter([
            'name' => $data['name'] === '' || mb_strlen($data['name']) > 60 ? 'Your name, please' : null,
            'email' => filter_var($data['email'], FILTER_VALIDATE_EMAIL) === false ? 'This is no address' : ($this->find('email', $data['email']) !== null ? 'There is one already' : null),
            'password' => strlen($data['password']) < 8 ? 'At least 8 characters' : null,
        ]);
        if ($errors !== []) {
            return $this->say($response, ['errors' => $errors], 422);
        }
        $this->db->prepare('INSERT INTO users (name, email, password, created_at) VALUES (:name, :email, :password, NOW())')
            ->execute(['name' => $data['name'], 'email' => $data['email'], 'password' => password_hash($data['password'], PASSWORD_BCRYPT, ['cost' => 4])]);
        return $this->say($response, array_diff_key($this->find('id', $this->db->lastInsertId()), ['password' => 1]), 201);
    }

    /** The check asks before the insert, and only the index knows. */
    public function registerSafely(Request $request, Response $response): Response
    {
        try {
            return $this->register($request, $response);
        } catch (PDOException $error) {
            return $error->getCode() === '23000' && str_contains($error->getMessage(), 'one_email') ? $this->say($response, ['errors' => ['email' => 'There is one already']], 422) : throw $error;
        }
    }

    public function loginForm(Request $request, Response $response): Response
    {
        return $this->show($response, 'login', ['token' => $request->getAttribute('token'), 'back' => $request->getQueryParams()['back'] ?? null]);
    }

    public function login(Request $request, Response $response): Response
    {
        $data = $request->getParsedBody();
        $user = $this->find('email', $data['email'] ?? '');
        $urls = RouteContext::fromRequest($request)->getRouteParser();
        if ($user === null || !password_verify($data['password'] ?? '', $user['password'])) {
            $this->session->flash('error', 'Nobody has this address and password');
            return $response->withStatus(303)->withHeader('Location', $urls->urlFor('login'));
        }
        $this->session->logIn($user['id']);
        $this->session->flash('success', "Welcome, {$user['name']}");
        return $response->withStatus(303)->withHeader('Location', $urls->urlFor('account'));
    }

    public function logout(Request $request, Response $response): Response
    {
        $this->session->logOut();
        return $response->withStatus(303)->withHeader('Location', '/login');
    }

    public function account(Request $request, Response $response): Response
    {
        return $this->show($response, 'account', ['user' => $this->find('id', $request->getAttribute('user')), 'token' => $request->getAttribute('token')]);
    }

    private function find(string $column, int|string $value): ?array
    {
        $statement = $this->db->prepare("SELECT id, name, email, password FROM users WHERE {$column} = ?");
        $statement->execute([$value]);
        return $statement->fetch() ?: null;
    }

    private function show(Response $response, string $template, array $data): Response
    {
        $data['messages'] = $this->session->takeMessages();
        ob_start();
        (static function () use ($template, $data): void {
            extract($data, EXTR_SKIP);
            require __DIR__ . "/../../templates/{$template}.php";
        })();
        $response->getBody()->write(ob_get_clean());
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    private function say(Response $response, array $data, int $status): Response
    {
        $response->getBody()->write(json_encode($data, JSON_THROW_ON_ERROR));
        return $response->withStatus($status)->withHeader('Content-Type', 'application/json');
    }
}
