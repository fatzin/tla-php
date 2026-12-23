<?php

require __DIR__ . '/../includes/bootstrap.php';

$_SESSION = [];
session_destroy();
setcookie(session_name(), '', time() - 3600, '/');
header('Location: /');
