--TEST--
What the interpreter does not do
--FILE--
<?php
echo "a";
echo file_get_contents("https://example.com");
--EXPECT--
ab
