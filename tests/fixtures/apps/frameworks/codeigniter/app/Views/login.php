<h1>Log in</h1>
<?php if ($error !== null): ?>
<p class="error"><?= esc($error) ?></p>
<?php endif ?>
<?= form_open('login') ?>
<input name="email" value="<?= esc(old('email', ''), 'attr') ?>">
<input name="password" type="password">
<button>Log in</button>
<?= form_close() ?>
