<?php

require __DIR__ . '/../includes/bootstrap.php';

echo 'before ';
$db->query("INSERT INTO products (name, price, stock) VALUES ('tea', 1, 1)");
echo 'never';
