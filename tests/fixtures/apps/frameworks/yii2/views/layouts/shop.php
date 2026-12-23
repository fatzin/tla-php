<?php

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var string $content */
?>
<?php $this->beginPage() ?>
<!DOCTYPE html>
<title><?= Html::encode($this->title) ?></title>
<?php $this->head() ?>
<?php $this->beginBody() ?>
<?php foreach (Yii::$app->session->getAllFlashes() as $kind => $message): ?>
<?= Html::tag('p', Html::encode(implode(' ', (array) $message)), ['class' => $kind]) ?>

<?php endforeach ?>
<?= $content ?>
<?php $this->endBody() ?>
<?php $this->endPage() ?>
