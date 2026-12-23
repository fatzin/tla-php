--TEST--
PHP refuses to compile it
--FILE--
<?php
abstract final class A {}
--EXPECTF--
Fatal error: Cannot use the final modifier on an abstract class in %s on line 2
