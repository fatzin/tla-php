--TEST--
Settings that a program is started with
--INI--
bcmath.scale=3
date.timezone=Asia/Tokyo
--FILE--
<?php
echo bcadd('1', '2'), ' ', date('H:i', 0), ' ', ini_get('bcmath.scale'), "\n";
?>
--EXPECT--
3.000 09:00 3
