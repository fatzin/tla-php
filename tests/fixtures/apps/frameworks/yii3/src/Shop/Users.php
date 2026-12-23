<?php

declare(strict_types=1);

namespace App\Shop;

use App\Shop\Input\Registration;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\IntegrityException;
use Yiisoft\Db\Expression\Expression;
use Yiisoft\Db\Query\Query;
use Yiisoft\Http\Status;
use Yiisoft\Input\Http\Attribute\Parameter\Body;
use Yiisoft\Input\Http\Attribute\Parameter\Query as FromQuery;
use Yiisoft\Security\PasswordHasher;
use Yiisoft\Session\Flash\FlashInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\Yii\View\Renderer\WebViewRenderer;

final readonly class Users
{
    private WebViewRenderer $view;
    private PasswordHasher $passwords;

    public function __construct(
        private ConnectionInterface $db,
        private SessionInterface $session,
        private FlashInterface $flash,
        private Answers $answers,
        WebViewRenderer $view,
    ) {
        $this->view = $view->withViewPath(__DIR__ . '/View')->withLayout(__DIR__ . '/View/layout.php');
        $this->passwords = new PasswordHasher(PASSWORD_BCRYPT, ['cost' => 4]);
    }

    public function register(Registration $input): ResponseInterface
    {
        $errors = $input->getValidationResult()->getErrorMessagesIndexedByPath();
        if ($errors === [] && (new Query($this->db))->from('users')->where(['email' => $input->email])->exists()) {
            $errors = ['email' => ['There is one already']];
        }
        if ($errors !== []) {
            return $this->answers->say(['errors' => $errors], Status::UNPROCESSABLE_ENTITY);
        }
        $key = $this->db->createCommand()->insertReturningPks('users', ['name' => $input->name, 'email' => $input->email, 'password' => $this->passwords->hash($input->password), 'created_at' => new Expression('NOW()')]);
        return $this->answers->say($key + ['name' => $input->name], Status::CREATED);
    }

    /** It asks before the insert, and only the index knows. */
    public function registerSafely(Registration $input): ResponseInterface
    {
        try {
            return $this->register($input);
        } catch (IntegrityException) {
            return $this->answers->say(['errors' => ['email' => ['There is one already']]], Status::UNPROCESSABLE_ENTITY);
        }
    }

    public function showLogin(#[FromQuery('back')] ?string $back = null): ResponseInterface
    {
        return $this->view->render('login', ['back' => $back, 'messages' => $this->flash->get('messages') ?? []]);
    }

    public function logIn(#[Body('email')] string $email = '', #[Body('password')] string $password = ''): ResponseInterface
    {
        $user = (new Query($this->db))->from('users')->where(['email' => $email])->one();
        if ($user === null || !$this->passwords->validate($password, $user['password'])) {
            $this->flash->add('messages', 'Nobody has this address and password');
            return $this->answers->redirect('login');
        }
        $this->session->regenerateId();
        $this->session->set('user', $user['id']);
        $this->flash->add('messages', "Welcome, {$user['name']}");
        return $this->answers->redirect('account');
    }

    public function account(ServerRequestInterface $request): ResponseInterface
    {
        $user = (new Query($this->db))->select(['id', 'name', 'email'])->from('users')->where(['id' => $request->getAttribute('user')])->one();
        return $this->view->render('account', ['user' => $user, 'messages' => $this->flash->get('messages') ?? []]);
    }

    public function logOut(): ResponseInterface
    {
        $this->session->destroy();
        return $this->answers->redirect('login', status: Status::SEE_OTHER);
    }
}
