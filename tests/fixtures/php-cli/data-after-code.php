#!/usr/bin/php
<?php
echo __COMPILER_HALT_OFFSET__, "\n"; echo \__COMPILER_HALT_OFFSET__, "\n"; var_dump(defined('__COMPILER_HALT_OFFSET__'));
$f = fopen(__FILE__, 'r'); fseek($f, __COMPILER_HALT_OFFSET__); var_dump(stream_get_contents($f)); var_dump(constant('__COMPILER_HALT_OFFSET__'));
function f() { return __COMPILER_HALT_OFFSET__; } var_dump(f());
var_dump(define("__COMPILER_HALT_OFFSET__", 2));
$f = tempnam(sys_get_temp_dir(), "x"); file_put_contents($f, "#!x\n#!y\n<?php echo __LINE__;"); include $f; unlink($f);
__halt_compiler(); data
more
