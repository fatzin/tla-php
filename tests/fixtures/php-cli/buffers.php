<?php
// What the functions of ob_start() do, and what they tell the callback of a buffer.
$log = [];
function h($text, $flags) { global $log; $log[] = [$text, $flags]; return strtoupper($text); }
ob_start('h'); echo 'a'; ob_flush(); echo 'b'; ob_flush(); echo 'c'; ob_clean(); echo 'd'; ob_end_flush();
echo "\n";
ob_start('h'); echo 'e'; ob_clean(); echo 'f'; var_dump(ob_get_flush()); echo "\n";
ob_start('h'); echo 'g'; ob_end_clean(); ob_start('h'); echo 'h'; $x = ob_get_clean(); echo $x, "\n";
ob_start(function ($t, $f) { global $log; $log[] = ['no', $t, $f]; return false; }); echo 'i'; ob_flush(); echo 'j'; ob_flush(); echo 'k'; ob_end_flush(); echo "\n";
ob_start(function ($t) { return null; }); echo 'null?'; ob_end_flush(); echo "\n";
ob_start(function ($t) { return true; }); echo 'true?'; ob_end_flush(); echo "\n";
ob_start(function ($t) { return ''; }); echo 'empty?'; ob_end_flush(); echo "\n";
ob_start(function ($t) { return 5; }); echo 'five?'; ob_end_flush(); echo "\n";
ob_start(function ($t) { echo 'inside'; return "[$t]"; }); echo 'x'; ob_end_flush(); echo "\n";
ob_start(function ($t) { return [1]; }); echo 'array'; ob_end_flush(); echo "\n";
ob_start('h'); ob_start('h'); echo 'nested'; var_dump(ob_list_handlers(), ob_get_level()); ob_end_flush(); echo 'outer'; ob_end_flush(); echo "\n";
foreach ($log as $l) echo json_encode($l), "\n";
$log = [];
foreach ([PHP_OUTPUT_HANDLER_CLEANABLE, PHP_OUTPUT_HANDLER_FLUSHABLE, PHP_OUTPUT_HANDLER_REMOVABLE, 0] as $flags) {
    ob_start(null, 0, $flags); echo "<$flags>"; $r = [ob_flush(), ob_clean(), ob_get_clean(), ob_get_flush(), ob_end_clean(), ob_end_flush()];
    $GLOBALS['all'][] = $r;
}
print_r(ob_get_status()); print_r(ob_get_status(true));
echo json_encode($all), "\n";


