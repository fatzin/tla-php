--TEST--
Input in another encoding
--INI--
mbstring.encoding_translation=1
input_encoding=ISO-8859-1
--GET--
x=%E1&y=1
--POST--
a=%E9&b[]=2
--COOKIE--
c=%E3
--FILE--
<?php
var_dump($_GET, $_POST, $_COOKIE);
foreach (['G', 'P', 'C', 'S', 'L', null] as $of) { var_dump(mb_http_input($of)); }
var_dump(mb_get_info('http_input'));
?>
--EXPECT--
array(2) {
  ["x"]=>
  string(2) "á"
  ["y"]=>
  string(1) "1"
}
array(2) {
  ["a"]=>
  string(2) "é"
  ["b"]=>
  array(1) {
    [0]=>
    string(1) "2"
  }
}
array(1) {
  ["c"]=>
  string(2) "ã"
}
string(10) "ISO-8859-1"
string(10) "ISO-8859-1"
string(10) "ISO-8859-1"
bool(false)
string(10) "ISO-8859-1"
string(10) "ISO-8859-1"
string(10) "ISO-8859-1"
