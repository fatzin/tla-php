<?php

// Counts once a minute, and keeps what it counted in a file.
require __DIR__ . '/../includes/bootstrap.php';

$file = BASE_PATH . '/cache/stats.json';
is_dir(dirname($file)) || mkdir(dirname($file), 0777, true);
if (isset($_GET['clear'])) {
    is_file($file) && unlink($file);
}
clearstatcache();
$isFresh = is_file($file) && filemtime($file) > time() - 60;
if (!$isFresh) {
    $row = $db->query('SELECT COUNT(*) AS products, SUM(stock) AS stock, AVG(price) AS price FROM products')->fetch_assoc();
    file_put_contents("{$file}.new", json_encode($row, JSON_PRETTY_PRINT), LOCK_EX);
    rename("{$file}.new", $file);
}
header('X-Cache: ' . ($isFresh ? 'hit' : 'miss'));
header('Content-Type: application/json');
readfile($file);
