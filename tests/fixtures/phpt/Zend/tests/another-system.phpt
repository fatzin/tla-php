--TEST--
Only for another system
--SKIPIF--
<?php if (PHP_OS_FAMILY !== "Windows") { die("skip only for Windows"); }
--FILE--
<?php
echo "a";
--EXPECT--
a
