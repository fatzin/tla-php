<?php

chdir('..');
require '../includes/bootstrap.php';
ob_start();
echo 'users: ' . $db->query('SELECT COUNT(*) AS n FROM users')->fetch_assoc()['n'];
$text = ob_get_clean();
header('X-Length: ' . strlen($text));
echo strtoupper($text), "\n", basename(getcwd()), ' ', $_SERVER['SCRIPT_NAME'], ' ', $GLOBALS['text'] === $text ? 'global' : 'other';
