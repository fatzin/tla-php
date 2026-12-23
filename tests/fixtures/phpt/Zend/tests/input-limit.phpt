--TEST--
More input than the limit allows
--INI--
max_input_vars=2
--GET--
x=1
--POST--
a=1&b=2&c=3&d=4
--COOKIE--
c=1; d=2; e=3
--FILE--
<?php
echo json_encode([$_GET, $_POST, $_COOKIE]), "\n";
?>
--EXPECT--
Warning: PHP Request Startup: Input variables exceeded 2. To increase the limit change max_input_vars in php.ini. in Unknown on line 0

Warning: PHP Request Startup: Input variables exceeded 2. To increase the limit change max_input_vars in php.ini. in Unknown on line 0
[{"x":"1"},{"a":"1","b":"2","c":"3"},{"c":"1","d":"2"}]
