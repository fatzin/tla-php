--TEST--
The headers of a request, and cookies with names that browsers protect
--INI--
expose_php=0
--COOKIE--
..Host-a=no; __Host-a=yes; b.c=1; b_c=2; d[x]=3
--FILE--
<?php
header('X-One: 1');
header('X-One-More: 1');
header('X-One: 2');
header('X-Two: 1');
header('X-Two: 2', false);
header('Content-Type: text/plain');
header_remove('x-one-more');
setcookie('name', 'a b', ['path' => '/x', 'httponly' => true]);
echo json_encode([$_COOKIE, headers_list(), http_response_code(), php_sapi_name()]), "\n";
header('Location: /y', true, 301);
ob_start();
echo json_encode([http_response_code(), headers_sent()]);
?>
--EXPECTF--
[{"__Host-a":"yes","b_c":"1","d":{"x":"3"}},["X-One: 2","X-Two: 1","X-Two: 2","Content-type: text\/plain;charset=UTF-8","Set-Cookie: name=a%20b; path=\/x; HttpOnly"],200,"cgi-fcgi"]

Warning: Cannot modify header information - headers already sent by (output started at %sanswer.php:10) in %sanswer.php on line 11
[200,true]
--EXPECTHEADERS--
X-One: 2
X-Two: 2
Content-type: text/plain;charset=UTF-8
