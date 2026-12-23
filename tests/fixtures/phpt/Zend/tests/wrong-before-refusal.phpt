--TEST--
What was printed before it stopped is already wrong
--FILE--
<?php
echo "a";
eval("echo 1;");
--EXPECT--
b1
