<?php

declare(strict_types=1);

use Yiisoft\Html\Html;

/**
 * @var Yiisoft\View\WebView $this
 * @var Yiisoft\Router\UrlGeneratorInterface $urlGenerator
 * @var Yiisoft\Yii\View\Renderer\Csrf $csrf
 * @var array{name: string} $user
 * @var list<string> $messages
 */

$this->setTitle($user['name']);
?>
<?php foreach ($messages as $message): ?>
<?= Html::p($message, ['class' => 'message']) ?>

<?php endforeach ?>
<h1><?= Html::encode($user['name']) ?></h1>
<?= Html::form()->post($urlGenerator->generate('logout'))->csrf($csrf)->open() . Html::submitButton('Log out') ?></form>
