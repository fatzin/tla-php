<!DOCTYPE html>
<title>Log in</title>
<?php require __DIR__ . '/messages.php' ?>
<form method="post">
<input type="hidden" name="token" value="<?= $token ?>">
<?php if ($back !== null): ?>
<input type="hidden" name="back" value="<?= htmlspecialchars($back) ?>">
<?php endif ?>
<input type="email" name="email"><input type="password" name="password"><button>Log in</button>
</form>
