<?php

if (isset($deep)) {
    unset($deep);
    return include __FILE__;
}
debug_print_backtrace();
echo (new Exception())->getTraceAsString(), "\n--\n";
foreach ([static fn () => strpos('a', 'b', 9), static fn () => missing()] as $call) {
    try {
        $call();
    } catch (Error $e) {
        echo $e->getTraceAsString(), "\n--\n";
    }
}
try {
    strpos('a', 'b', 9);
} catch (Error $e) {
    echo $e->getTraceAsString(), "\n--\n";
}
set_error_handler(static function () {
    debug_print_backtrace();
    return true;
});
echo $undefined;
hex2bin('a');
restore_error_handler();
