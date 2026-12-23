<?php

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var app\models\User $user */
$this->title = $user->name;
?>
<h1><?= Html::encode($user->name) ?></h1>
<?= Html::beginForm(['user/logout']) . Html::submitButton('Log out') . Html::endForm() ?>
