<?php

namespace app\models;

use Yii;
use yii\base\Model;

class LoginForm extends Model
{
    public $email;
    public $password;

    public function rules()
    {
        return [[['email', 'password'], 'required'], ['password', 'checkPassword']];
    }

    public function checkPassword($attribute)
    {
        if (!$this->hasErrors() && User::findOne(['email' => $this->email])?->isPassword($this->password) !== true) {
            $this->addError($attribute, 'Nobody has this address and password');
        }
    }

    public function login(): bool
    {
        return $this->validate() && Yii::$app->user->login(User::findOne(['email' => $this->email]));
    }
}
