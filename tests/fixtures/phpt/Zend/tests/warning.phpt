--TEST--
PHP warns and goes on
--FILE--
<?php
echo $nothing;
--EXPECTF--
Warning: Undefined variable $nothing in %s on line %d
