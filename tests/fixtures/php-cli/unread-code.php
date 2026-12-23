<?php

// What PHP never compiles, it says nothing about: the right side of `false &&` and `true ||`.

$x = 1;
false && "${x}1";
true || "${x}2";
true && "${x}3";
false || "${x}4";
0 && "${x}5";
'' && "${x}6";
'a' || "${x}7";
null && "${x}8";
!true && "${x}9";
false && $x && "${x}10";
$x && false && "${x}11";
(false && $x) || "${x}12";
FALSE and "${x}13";
1.5 or "${x}14";
false && (integer) 1;
false && (function () { return "${x}15"; });
false && (function ($a = 1, $b) { });
false && (function () { switch (1) { case 1; } });
false xor "${x}16";
false ? "${x}17" : "${x}18";
false ?? "${x}19";
if (false) {
    echo "${x}20";
}
[] && "${x}21";
1 - 1 && "${x}22";
\false && "${x}23";
PHP_VERSION_ID && "${x}24";
-1 || "${x}25";
(bool) 0 && "${x}26";
'a' . 'b' || "${x}27";
echo "end\n";
