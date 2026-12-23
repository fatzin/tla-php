<h1><?= esc($user->name) ?></h1>
<?php if (session()->has('message')): ?>
<p class="message"><?= esc(session('message')) ?></p>
<?php endif ?>
<?= form_open('logout') ?>
<button>Log out</button>
<?= form_close() ?>
