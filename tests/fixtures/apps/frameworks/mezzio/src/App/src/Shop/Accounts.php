<?php

declare(strict_types=1);

namespace App\Shop;

use App\Session\CsrfMiddleware;
use App\Session\Session;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Laminas\Diactoros\Response\HtmlResponse;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\Response\RedirectResponse;
use Laminas\Escaper\Escaper;
use Mezzio\Helper\UrlHelper;
use Mezzio\Router\RouteResult;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class Accounts implements RequestHandlerInterface
{
    public function __construct(private readonly Connection $db, private readonly UrlHelper $urls)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $session = $request->getAttribute(Session::class);
        $data = (array) $request->getParsedBody();
        return match ($request->getAttribute(RouteResult::class)->getMatchedRouteName()) {
            'register' => $this->register($data),
            'register-safely' => $this->registerSafely($data),
            'login' => $this->showLogin($session),
            'login.send' => $this->logIn($session, $data),
            'logout' => $this->logOut($session),
            'account' => $this->showAccount($session),
        };
    }

    private function register(array $data): ResponseInterface
    {
        $errors = array_filter([
            'name' => ($data['name'] ?? '') === '' ? 'Your name, please' : null,
            'email' => match (true) {
                filter_var($data['email'] ?? '', FILTER_VALIDATE_EMAIL) === false => 'This is no address',
                $this->db->fetchOne('SELECT 1 FROM users WHERE email = :email', ['email' => $data['email']]) !== false => 'There is one already',
                default => null,
            },
            'password' => strlen($data['password'] ?? '') < 8 ? 'At least 8 characters' : null,
        ]);
        if ($errors !== []) {
            return new JsonResponse(['errors' => $errors], 422);
        }
        $this->db->createQueryBuilder()->insert('users')->values(['name' => ':name', 'email' => ':email', 'password' => ':password', 'created_at' => ':now'])
            ->setParameters(['name' => $data['name'], 'email' => $data['email'], 'password' => password_hash($data['password'], PASSWORD_BCRYPT, ['cost' => 4])])
            ->setParameter('now', new DateTimeImmutable(), Types::DATETIME_IMMUTABLE)->executeStatement();
        return new JsonResponse($this->db->fetchAssociative('SELECT id, name, email FROM users WHERE id = ?', [$this->db->lastInsertId()]), 201);
    }

    /** The check asks before the insert, and only the index knows. */
    private function registerSafely(array $data): ResponseInterface
    {
        try {
            return $this->register($data);
        } catch (UniqueConstraintViolationException) {
            return new JsonResponse(['errors' => ['email' => 'There is one already']], 422);
        }
    }

    private function showLogin(Session $session): ResponseInterface
    {
        $token = CsrfMiddleware::makeToken($session);
        return $this->show('Log in', "<form method=\"post\"><input type=\"hidden\" name=\"__csrf\" value=\"{$token}\"><input name=\"email\"><input type=\"password\" name=\"password\"></form>", $session);
    }

    private function logIn(Session $session, array $data): ResponseInterface
    {
        $user = $this->db->createQueryBuilder()->select('id', 'name', 'password')->from('users')->where('email = :email')->setParameter('email', $data['email'] ?? '')->setMaxResults(1)->fetchAssociative();
        if ($user === false || !password_verify($data['password'] ?? '', $user['password'])) {
            $session->set('message', 'Nobody has this address and password');
            return new RedirectResponse($this->urls->generate('login'), 303);
        }
        $session->renew();
        $session->set('user', $user['id']);
        $session->set('message', "Welcome, {$user['name']}");
        return new RedirectResponse($this->urls->generate('account'), 303);
    }

    private function logOut(Session $session): ResponseInterface
    {
        $session->clear();
        $session->renew();
        return new RedirectResponse($this->urls->generate('login'), 303);
    }

    private function showAccount(Session $session): ResponseInterface
    {
        $token = CsrfMiddleware::makeToken($session);
        $name = $this->db->fetchOne('SELECT name FROM users WHERE id = ?', [$session->get('user')]);
        return $this->show($name, "<form method=\"post\" action=\"{$this->urls->generate('logout')}\"><input type=\"hidden\" name=\"__csrf\" value=\"{$token}\"><button>Log out</button></form>", $session);
    }

    private function show(string $title, string $body, Session $session): ResponseInterface
    {
        $escaper = new Escaper('utf-8');
        $message = $session->take('message');
        return new HtmlResponse("<!DOCTYPE html>\n<title>{$escaper->escapeHtml($title)}</title>\n" . ($message === null ? '' : "<p>{$escaper->escapeHtml($message)}</p>\n") . "{$body}\n");
    }
}
