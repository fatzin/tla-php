<?php

declare(strict_types=1);

use Yiisoft\Html\Html;

/**
 * @var Yiisoft\View\WebView $this
 * @var Yiisoft\Router\UrlGeneratorInterface $urlGenerator
 * @var Yiisoft\Yii\View\Renderer\Csrf $csrf
 * @var string|null $back
 * @var list<string> $messages
 */

$this->setTitle('Log in');
$form = Html::form()->post($urlGenerator->generate('login/send'))->csrf($csrf)->addAttributes(['data-back' => $back]);
?>
<?php foreach ($messages as $message): ?>
<?= Html::p($message, ['class' => 'message']) ?>

<?php endforeach ?>
<?= $form->open() ?>

<?= Html::input('email', 'email', null, ['required' => true]) . Html::passwordInput('password') . Html::submitButton('Log in') ?>

<?= $form->close() ?>
