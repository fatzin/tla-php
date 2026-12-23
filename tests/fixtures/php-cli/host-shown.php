<?php

$d = new DateInterval('P1D'); var_dump(count(get_object_vars($d)), json_encode($d));
$s2 = 'b'; $array = ['1', 2, 1.1, null, 'a', &$s2]; $a = preg_grep('/./', $array); $s2 = 'y'; var_dump($a, preg_grep('/a/', [[], 'a']));
class A {} var_dump(ctype_alpha(new A), ctype_digit(5), ctype_digit([]));
class T { function __toString() { return 'abc'; } } var_dump(ctype_alpha(new T));
echo MT_RAND_PHP, "\n"; echo SUNFUNCS_RET_STRING, "\n"; echo DATE_RFC7231, "\n"; echo DateTimeInterface::RFC7231, "\n"; echo DateTime::RFC7231, "\n"; echo constant('MT_RAND_PHP'), "\n";
class Name { function __toString() { return 'ISO-8859-1'; } } class None {}
$list = [new Name, 'UTF-8']; var_dump(bin2hex(mb_convert_encoding("\xe9", 'UTF-8', $list))); var_dump($list);
try { mb_convert_encoding('a', 'UTF-8', [new None]); } catch (Error $e) { echo $e->getMessage(), "\n"; }
