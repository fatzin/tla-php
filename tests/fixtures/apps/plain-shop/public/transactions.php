<?php

// What both extensions know of a transaction that is begun and ended in different ways.
header('Content-Type: text/plain');
$config = require __DIR__ . '/../includes/config.php';
$credit = static fn ($db) => $db->query('SELECT credit FROM users WHERE id = 1');
if (($_GET['with'] ?? '') === 'mysqli') {
    $db = new mysqli($config['host'], $config['user'], $config['password'], $config['name']);
    $db->begin_transaction();
    $db->query('UPDATE users SET credit = 10 WHERE id = 1');
    $db->begin_transaction(); // commits the first one
    $db->query('UPDATE users SET credit = 20 WHERE id = 1');
    $db->rollback();
    echo $credit($db)->fetch_column(), "\n";
    $db->autocommit(false);
    $db->query('UPDATE users SET credit = 30 WHERE id = 1');
    $db->savepoint('one');
    $db->query('UPDATE users SET credit = 40 WHERE id = 1');
    $db->query('SAVEPOINT two');
    $db->query('UPDATE users SET credit = 50 WHERE id = 1');
    $db->query('ROLLBACK TO one');
    try {
        $db->query('RELEASE SAVEPOINT two');
    } catch (mysqli_sql_exception $error) {
        echo $error->getCode(), ' ', $error->getMessage(), "\n";
    }
    $db->commit();
    echo $credit($db)->fetch_column(), "\n";
    $db->query('UPDATE users SET credit = 60 WHERE id = 1');
    exit("The end undoes it\n");
}
$db = new PDO("mysql:host={$config['host']};dbname={$config['name']}", $config['user'], $config['password']);
$say = static function (string $what) use ($db): void {
    echo $what, ': ', $db->inTransaction() ? 'open' : 'closed', "\n";
};
$db->exec('START TRANSACTION');
$say('START TRANSACTION');
try {
    $db->beginTransaction();
} catch (PDOException $error) {
    echo $error->getMessage(), "\n";
}
$db->exec('UPDATE users SET credit = 70 WHERE id = 1');
$db->commit();
$say('commit()');
$db->beginTransaction();
$db->exec('UPDATE users SET credit = 80 WHERE id = 1');
$db->exec('ROLLBACK');
$say('ROLLBACK');
try {
    $db->rollBack();
} catch (PDOException $error) {
    echo $error->getMessage(), "\n";
}
$db->exec('COMMIT');
$db->exec('SAVEPOINT alone');
try {
    $db->exec('ROLLBACK TO SAVEPOINT alone');
} catch (PDOException $error) {
    echo $error->getMessage(), "\n";
}
echo $credit($db)->fetchColumn(), "\n";
$db->exec('BEGIN');
$db->exec('UPDATE users SET credit = 90 WHERE id = 1');
echo "The end undoes it\n";
