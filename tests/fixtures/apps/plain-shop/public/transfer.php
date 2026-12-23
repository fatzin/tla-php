<?php

// Gives credit to other users. All of them get it or none does, except for the tip, which may fail alone.
require __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
$user = need_user();
$input = json_decode(file_get_contents('php://input'), true);
if (json_last_error() !== JSON_ERROR_NONE || !is_array($input['to'] ?? null)) {
    http_response_code(400);
    // Since PHP 8.6 it also says where.
    exit(json_encode(['error' => preg_replace('/ near location .*/', '', json_last_error_msg())]));
}
$db->begin_transaction();
try {
    foreach ($input['to'] as $email => $amount) {
        $db->execute_query('UPDATE users SET credit = credit - ? WHERE id = ?', [$amount, $user['id']]);
        $db->execute_query('UPDATE users SET credit = credit + ? WHERE email = ?', [$amount, $email]);
        if ($db->affected_rows !== 1) {
            throw new DomainException("Nobody has the address {$email}");
        }
    }
    if (isset($input['tip'])) {
        $db->savepoint('tip');
        $db->execute_query('UPDATE users SET credit = credit - ? WHERE id = ?', [$input['tip'], $user['id']]);
        if ($db->execute_query('SELECT credit FROM users WHERE id = ?', [$user['id']])->fetch_column() < 0) {
            $db->query('ROLLBACK TO SAVEPOINT tip');
        }
    }
    if ($db->query("SELECT credit FROM users WHERE id = {$user['id']} FOR UPDATE")->fetch_column() < 0) {
        throw new DomainException('You do not have that much');
    }
    $db->commit();
    echo json_encode(['left' => $db->query("SELECT credit FROM users WHERE id = {$user['id']}")->fetch_object()->credit]);
} catch (DomainException $error) {
    $db->rollback();
    http_response_code(422);
    echo json_encode(['error' => $error->getMessage()], JSON_UNESCAPED_SLASHES);
}
