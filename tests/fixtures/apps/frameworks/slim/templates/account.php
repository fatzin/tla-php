<!DOCTYPE html>
<title><?= htmlspecialchars($user['name']) ?></title>
<?php require __DIR__ . '/messages.php' ?>
<h1><?= htmlspecialchars($user['name']) ?></h1>
<form method="post" action="/logout"><input type="hidden" name="token" value="<?= $token ?>"><button>Log out</button></form>
