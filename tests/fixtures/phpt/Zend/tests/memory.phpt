--TEST--
A function that needs more memory than the program may use
--INI--
memory_limit=8M
--FILE--
<?php
register_shutdown_function(function () { echo "the end\n"; });
echo "start\n";
str_repeat('ab', 20_000_000);
echo "not reached\n";
?>
--EXPECTF--
start

Fatal error: Allowed memory size of 8388608 bytes exhausted%s(tried to allocate %d bytes) in %s on line 4
the end
