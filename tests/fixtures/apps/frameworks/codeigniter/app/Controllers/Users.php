<?php

namespace App\Controllers;

use App\Models\UserModel;
use CodeIgniter\API\ResponseTrait;
use CodeIgniter\Database\Exceptions\DatabaseException;

class Users extends BaseController
{
    use ResponseTrait;

    protected $helpers = ['form'];

    public function register()
    {
        $users = model(UserModel::class);
        $data = $this->request->getPost(['name', 'email', 'password']);
        if (!$this->validateData($data, ['name' => 'required|max_length[60]', 'email' => 'required|valid_email|is_unique[users.email]', 'password' => 'required|min_length[8]'])) {
            return $this->failValidationErrors($this->validator->getErrors());
        }
        return $this->respondCreated($users->find($users->insert($this->validator->getValidated())));
    }

    /** The rule asks before the insert, and only the index knows. */
    public function registerSafely()
    {
        try {
            return $this->register();
        } catch (DatabaseException $error) {
            if ($error->getCode() !== 1062) {
                throw $error;
            }
            return $this->failValidationErrors(['email' => 'There is one already']);
        }
    }

    public function loginForm()
    {
        return view('login', ['error' => session()->getFlashdata('error')]);
    }

    public function login()
    {
        $user = model(UserModel::class)->where('email', (string) $this->request->getPost('email'))->first();
        if ($user === null || !password_verify((string) $this->request->getPost('password'), $user->password)) {
            return redirect()->to('/login')->withInput()->with('error', 'Nobody has this address and password');
        }
        session()->regenerate(true);
        session()->set('user_id', $user->id);
        return redirect()->to('/account')->with('message', "Welcome, {$user->name}");
    }

    public function logout()
    {
        session()->destroy();
        return redirect()->to('/login');
    }

    public function account()
    {
        return view('account', ['user' => model(UserModel::class)->find(session('user_id'))]);
    }
}
