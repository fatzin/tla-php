<?php

$_SERVER['argc'] > 1 or exit("usage: report.php <least>\n");
$least = $argv[1];
require __DIR__ . '/../includes/functions.php';
$config = require __DIR__ . '/../includes/config.php';
$link = mysqli_connect($config['host'], $config['user'], $config['password'], $config['name']);
$result = mysqli_query($link, 'SELECT name, stock FROM products WHERE stock >= ' . (int) $least . ' ORDER BY id');
while ($row = mysqli_fetch_row($result)) {
    printf("%-10s %3d\n", $row[0], $row[1]);
}
exit(mysqli_num_rows($result) === 0 ? 3 : 0);
