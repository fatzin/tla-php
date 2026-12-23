--TEST--
A long list counts for the memory limit
--INI--
memory_limit=8M
--FILE--
<?php
$n = array_fill(0, 20000, "abc"); mb_convert_variables("UTF-8", "UTF-8", $n); echo "fits\n"; unset($n);
$n = array_fill(0, 200000, "abc"); echo "made\n"; mb_convert_variables("UTF-8", "UTF-8", $n); echo "never\n";
?>
--EXPECTF--
fits
made

Fatal error: Allowed memory size of 8388608 bytes exhausted%S(tried to allocate %d bytes) in %s on line %d
