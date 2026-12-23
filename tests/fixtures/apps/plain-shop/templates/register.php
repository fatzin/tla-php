<form method="post">
<input type="hidden" name="token" value="<?= token() ?>">
<?php foreach (['name', 'email', 'password'] as $field): ?>
<input name="<?= $field ?>"<?= $field === 'password' ? ' type="password"' : ' value="' . e($given[$field] ?? '') . '"' ?>><?= isset($errors[$field]) ? "<em>{$errors[$field]}</em>" : '' ?>

<?php endforeach ?>
</form>
