<?php

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var app\models\LoginForm $form */
$this->title = 'Log in';
?>
<?= Html::beginForm(['user/login']) ?>
<?= Html::label('Address', 'email') . Html::input('email', 'email', $form->email, ['id' => 'email', 'required' => true]) ?>
<?= Html::passwordInput('password') . Html::submitButton('Log in', ['class' => ['button', 'big']]) ?>
<?= Html::endForm() ?>
