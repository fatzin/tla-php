<?php

// When a session tells the browser its identifier, and what may be kept of its pages.
$how = $_GET['how'] ?? '';
if ($how === 'long') {
    ini_set('session.cookie_lifetime', '7200');
} elseif ($how === 'given') {
    session_id('abc');
} elseif (str_starts_with($how, 'limit-')) {
    session_cache_limiter(substr($how, 6));
    session_cache_expire(10);
}
session_start();
$_SESSION['seen'] = ($_SESSION['seen'] ?? 0) + 1;
if ($how === 'twice') {
    session_write_close();
    $_SESSION['seen'] = 100;
    session_start();
} elseif ($how === 'renewed') {
    session_regenerate_id();
} elseif ($how === 'aborted') {
    session_abort();
}
echo $_SESSION['seen'], ' ', session_status() === PHP_SESSION_ACTIVE ? 'open' : 'closed', ' ', session_cache_limiter();
