<?php
var_dump(array_keys($GLOBALS), array_keys(get_defined_vars()), isset($_SERVER['argv']), isset($_SESSION));
function f() { return [count($_GET), $_SERVER['argc'], isset($_REQUEST), isset($argv)]; } echo json_encode(f()), "\n";
$_GET['a'] = 1; function g() { $_GET['b'] = 2; $x = &$_POST['z']; $x = 3; unset($_GET['a']); return $_GET; } g(); echo json_encode([$_GET, $GLOBALS['_GET'], $_POST]), "\n";
echo $_SESSION; echo @$_SERVER['nothing']; foreach ($_COOKIE as $c) {} $_SESSION['k'] = 1; function h() { return $_SESSION; } echo json_encode(h()), "\n"; var_dump(array_keys($GLOBALS));
