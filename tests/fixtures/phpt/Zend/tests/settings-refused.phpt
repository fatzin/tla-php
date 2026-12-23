--TEST--
A setting that PHP does not take when it starts
--INI--
date.timezone=
--FILE--
<?php
echo date('e'), "\n";
?>
--EXPECT--
Warning: PHP Startup: Invalid date.timezone value '', using 'UTC' instead in Unknown on line 0
UTC
