--TEST--
A body that is not read, for the output began before
--INI--
max_input_vars=2
--GET--
x=1&y=2&z=3
--POST--
a=1
--FILE--
<?php
echo json_encode([$_GET, $_POST, $_COOKIE]), "\n";
?>
--EXPECT--
Warning: PHP Request Startup: Input variables exceeded 2. To increase the limit change max_input_vars in php.ini. in Unknown on line 0
[{"x":"1","y":"2"},[],[]]
