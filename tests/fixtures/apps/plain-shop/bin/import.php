#!/usr/bin/env php
<?php

// Adds the products of a file. What it says goes to STDOUT, and what is wrong to STDERR.
$options = getopt('', ['file:', 'dry-run'], $rest);
if (!isset($options['file']) || $rest !== $argc) {
    fwrite(STDERR, "usage: import.php --file=<csv> [--dry-run]\n");
    exit(2);
}
$config = require __DIR__ . '/../includes/config.php';
$pdo = new PDO("mysql:host={$config['host']};dbname={$config['name']}", $config['user'], $config['password']);
$file = @fopen(dirname(__DIR__) . "/data/{$options['file']}", 'r');
if ($file === false) {
    fwrite(STDERR, "There is no file {$options['file']}\n");
    exit(1);
}
$names = fgetcsv($file, escape: '');
$insert = $pdo->prepare('INSERT INTO products (name, price, stock) VALUES (:name, :price, :stock) ON DUPLICATE KEY UPDATE stock = stock + VALUES(stock)');
$pdo->beginTransaction();
$count = 0;
while (($row = fgetcsv($file, escape: '')) !== false) {
    $row = array_combine($names, $row);
    $insert->execute(['stock' => (int) $row['stock']] + $row);
    fprintf(STDOUT, "%-15s %6.2f %s\n", $row['name'], $row['price'], ['same', 'new', 'more'][$insert->rowCount()]);
    $count++;
}
fclose($file);
isset($options['dry-run']) ? $pdo->rollBack() : $pdo->commit();
$out = fopen('php://stdout', 'w');
fputs($out, "{$count} products" . PHP_EOL);
echo isset($options['dry-run']) ? "Nothing was kept\n" : "Done\n";
