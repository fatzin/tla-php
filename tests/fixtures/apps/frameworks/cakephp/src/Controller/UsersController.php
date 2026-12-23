<?php

declare(strict_types=1);

namespace App\Controller;

use Cake\Database\Exception\QueryException;
use Cake\Http\Response;

class UsersController extends AppController
{
    public function register(): Response
    {
        $user = $this->Users->newEntity($this->request->getData());
        return $this->Users->save($user) ? $this->say($user, 201) : $this->say(['errors' => $user->getErrors()], 422);
    }

    /** The rule asks before the insert, and only the index knows. */
    public function registerSafely(): Response
    {
        try {
            return $this->register();
        } catch (QueryException $error) {
            if ($error->getPrevious()?->errorInfo[1] !== 1062) {
                throw $error;
            }
            return $this->say(['errors' => ['email' => ['_isUnique' => 'There is one already']]], 422);
        }
    }

    public function login(): ?Response
    {
        if (!$this->request->is('post')) {
            return null;
        }
        $user = $this->Users->findByEmail((string) $this->request->getData('email'))->first();
        if ($user === null || !password_verify((string) $this->request->getData('password'), $user->password)) {
            $this->Flash->error('Nobody has this address and password');
            return null;
        }
        $this->request->getSession()->renew();
        $this->request->getSession()->write('Auth', ['id' => $user->id]);
        $this->Flash->success("Welcome, {$user->name}");
        return $this->redirect($this->request->getQuery('redirect', '/account'));
    }

    public function logout(): ?Response
    {
        $this->request->getSession()->destroy();
        return $this->redirect(['action' => 'login']);
    }

    public function account(): void
    {
        $this->set('user', $this->Users->get($this->request->getSession()->read('Auth.id')));
    }
}
