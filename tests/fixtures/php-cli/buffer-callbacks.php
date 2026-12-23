<?php
// Callbacks of ob_start() that PHP refuses, their names, and what they return.
$said = [];
set_error_handler(function ($l, $m) { $GLOBALS['said'][] = "[$l] $m"; return true; });
function say($w) { global $said; echo "-- $w: ", json_encode($said), "\n"; $said = []; }
class H { static function s($t) { return "s($t)"; } function m($t) { return "m($t)"; } function __invoke($t) { return "i($t)"; } }
function h($t) { return "h($t)"; }
foreach (['nofunc', 'H::nope', [], ['H', 'nope'], [1, 2], 5, new stdClass, ''] as $bad) { $r = ob_start($bad); if ($r) { echo 'x'; ob_end_flush(); } var_dump($r); say('bad'); }
foreach (['h', 'H::s', ['H', 's'], [new H, 'm'], new H, fn ($t) => "f($t)", 'strrev'] as $good) { try { ob_start($good); echo 'x'; $n = ob_list_handlers(); $st = ob_get_status(); ob_end_flush(); echo ' ', json_encode($n), json_encode($st), "\n"; } catch (Throwable $e) { while (ob_get_level()) ob_end_clean(); echo get_class($e), $e->getMessage(), "\n"; } say('good'); }
ob_start(function ($t) { echo 'inside'; return "[$t]"; }); echo 'x'; ob_end_flush(); say('echo inside');
foreach ([null, true, false, 5, 1.5, new H, [1]] as $v) { try { ob_start(fn ($t) => $v); echo 'x'; ob_end_flush(); } catch (Throwable $e) { echo get_class($e), $e->getMessage(); } say('returns ' . gettype($v)); }
try { ob_start(function ($t) { throw new Exception('thrown'); }); echo 'x'; ob_end_flush(); } catch (Throwable $e) { echo get_class($e), $e->getMessage(), ob_get_level(); } say('throws');
foreach (['ob_flush', 'ob_clean', 'ob_end_flush', 'ob_end_clean', 'ob_get_flush', 'ob_get_clean', 'ob_get_contents', 'ob_get_length', 'ob_get_level', 'ob_list_handlers', 'ob_get_status'] as $f) { $r = $f(); echo json_encode($r), ' '; say($f); }
ob_start(function ($t) { return false; }); echo 'one'; ob_flush(); echo 'two'; $r = [ob_get_contents(), ob_get_length()]; $st = ob_get_status(); ob_clean(); echo 'three'; $q = ob_get_clean(); echo 'four', json_encode([$r, $q, $st]); say('disabled');
ob_start(null, 0, 0); echo 'locked'; ob_start(); echo 'free'; ob_end_flush(); say('locked');
ob_start('h', 0, PHP_OUTPUT_HANDLER_STDFLAGS ^ PHP_OUTPUT_HANDLER_REMOVABLE); echo 'H'; ob_flush(); echo 'I'; ob_clean(); echo 'J'; ob_end_flush(); echo 'K'; say('not removable');
ob_start(null, -5); echo json_encode(ob_get_status()); ob_end_flush(); say('negative');
ob_implicit_flush(false); say('implicit');
