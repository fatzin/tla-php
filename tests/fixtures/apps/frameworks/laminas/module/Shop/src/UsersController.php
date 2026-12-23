<?php

declare(strict_types=1);

namespace Shop;

use Laminas\Db\Adapter\Exception\InvalidQueryException;
use Laminas\Filter\StringTrim;
use Laminas\InputFilter\Input;
use Laminas\InputFilter\InputFilter;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\Validator\Callback;
use Laminas\Validator\EmailAddress;
use Laminas\Validator\StringLength;
use Laminas\View\Model\JsonModel;
use Laminas\View\Model\ViewModel;

class UsersController extends AbstractActionController
{
    public function __construct(private readonly UsersTable $users, private readonly Session $session)
    {
    }

    public function registerAction()
    {
        $filter = $this->makeFilter();
        $filter->setData($this->params()->fromPost());
        if (!$filter->isValid()) {
            $this->getResponse()->setStatusCode(422);
            return new JsonModel(['errors' => $filter->getMessages()]);
        }
        $user = $this->users->add($filter->getValues());
        $this->getResponse()->setStatusCode(201);
        return new JsonModel(['user' => $user]);
    }

    /** The filter asks before the insert, and only the index knows. */
    public function registerSafelyAction()
    {
        try {
            return $this->registerAction();
        } catch (InvalidQueryException $error) {
            if ($error->getPrevious()?->errorInfo[1] !== 1062) {
                throw $error;
            }
            $this->getResponse()->setStatusCode(422);
            return new JsonModel(['errors' => ['email' => ['There is one already']]]);
        }
    }

    private function makeFilter(): InputFilter
    {
        $name = new Input('name');
        $name->getFilterChain()->attach(new StringTrim());
        $name->getValidatorChain()->attach(new StringLength(['max' => 60]));
        $email = new Input('email');
        $email->getValidatorChain()->attach(new EmailAddress(['useDomainCheck' => false]), true)
            ->attach(new Callback(['callback' => fn ($email) => $this->users->findBy('email', $email) === null, 'messages' => ['callbackValue' => 'There is one already']]));
        $password = new Input('password');
        $password->getValidatorChain()->attach(new StringLength(['min' => 8]));
        return (new InputFilter())->add($name)->add($email)->add($password);
    }

    public function loginAction()
    {
        if ($this->getRequest()->isPost()) {
            $user = $this->users->findBy('email', (string) $this->params()->fromPost('email'));
            if ($user !== null && $user->isPassword((string) $this->params()->fromPost('password'))) {
                $this->session->logIn($user->id);
                $this->session->flash("Welcome, {$user->name}");
                return $this->redirect()->toRoute('account');
            }
            $this->session->flash('Nobody has this address and password');
            return $this->redirect()->toRoute('login');
        }
        return $this->show(['back' => $this->params()->fromQuery('back')]);
    }

    public function logoutAction()
    {
        $this->session->logOut();
        return $this->redirect()->toRoute('login')->setStatusCode(303);
    }

    public function accountAction()
    {
        return $this->show(['user' => $this->users->findBy('id', $this->session->get('user'))]);
    }

    private function show(array $data): ViewModel
    {
        $this->layout('layout/shop');
        $this->layout()->setVariable('messages', $this->session->takeMessages());
        return new ViewModel($data + ['token' => $this->session->getToken()]);
    }
}
