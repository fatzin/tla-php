--TEST--
Headers on the command line, and the output handler that looks at them
--FILE--
<?php
header('Content-Type: text/html');
ob_start();
ob_start('mb_output_handler');
mb_http_output('EUC-JP');
echo "テスト";
ob_end_flush();
$t = ob_get_clean(); 
$l = [headers_sent(), http_response_code(), header('X-One: 1'), http_response_code(404), http_response_code()];
header('X-One: 2', false);
setcookie('name', 'a b');
$l[] = array_slice(headers_list(), 1);
header_remove('X-One');
$l[] = count(headers_list());
try { setcookie('a=b', 'x'); } catch (ValueError $e) { $l[] = $e->getMessage(); }
var_dump(bin2hex($t), $l);
?>
--EXPECT--
string(12) "a5c6a5b9a5c8"
array(8) {
  [0]=>
  bool(false)
  [1]=>
  bool(false)
  [2]=>
  NULL
  [3]=>
  bool(true)
  [4]=>
  int(404)
  [5]=>
  array(0) {
  }
  [6]=>
  int(0)
  [7]=>
  string(103) "setcookie(): Argument #1 ($name) cannot contain "=", ",", ";", " ", "\t", "\r", "\n", "\013", or "\014""
}
