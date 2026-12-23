<?php $this->assign('title', 'Log in') ?>
<?= $this->Form->create() ?>
<?= $this->Form->control('email', ['type' => 'email', 'required' => true]) ?>
<?= $this->Form->control('password') ?>
<?= $this->Form->button('Log in') ?>
<?= $this->Form->end() ?>
