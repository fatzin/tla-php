--TEST--
Mail that goes to a file
--INI--
sendmail_path=tee ms.eml >/dev/null
mail.add_x_header=0
--FILE--
<?php
chdir(__DIR__); $f = 'ms.eml';
function show() { global $f; echo str_replace("\r\n", "[CRLF]\n", file_get_contents($f)), "----\n"; }
var_dump(mb_send_mail('ana@example.com', 'Olá, isto é um assunto muito longo para caber em uma única linha só', "Olá\nmundo")); show();
mb_send_mail("ana@example.com \n", 'Plain', 'text', "From: x@example.com\r\nContent-Type: text/html; charset=\"ISO-8859-1\"\r\n"); show();
mb_send_mail('ana@example.com', 'é', 'é', ['From' => 'x@example.com', 'Content-Transfer-Encoding' => '8bit', 'MIME-Version' => '2.0']); show();
mb_language('Japanese'); mb_send_mail('ana@example.com', 'テスト', 'テスト'); show();
mb_language('English'); mb_send_mail('ana@example.com', 'caf é', 'é'); show();
mb_language('uni'); mb_send_mail('ana@example.com', '', '', "Content-Type: text/plain; charset=nothing\nContent-Transfer-Encoding: other"); show();
mb_send_mail('ana@example.com', '', '', "Content-Type: text/plain; format=flowed; charset=ISO-8859-1"); show();
try { mb_send_mail('a', "b\0", 'c'); } catch (ValueError $e) { echo $e->getMessage(), "\n"; }
unlink($f);
?>
--EXPECTF--
bool(true)
To: ana@example.com[CRLF]
Subject: =?UTF-8?B?T2zDoSwgaXN0byDDqSB1bSBhc3N1bnRv?=[CRLF]
 =?UTF-8?B?IG11aXRvIGxvbmdvIHBhcmEgY2FiZXIgZW0gdW1hIMO6bmljYSBsaW5oYSBz?=[CRLF]
 =?UTF-8?B?w7M=?=[CRLF]
MIME-Version: 1.0[CRLF]
Content-Type: text/plain; charset=UTF-8[CRLF]
Content-Transfer-Encoding: BASE64[CRLF]
[CRLF]
T2zDoQptdW5kbw==[CRLF]
----
To: ana@example.com[CRLF]
Subject: Plain[CRLF]
From: x@example.com[CRLF]
Content-Type: text/html; charset="ISO-8859-1"[CRLF]
MIME-Version: 1.0[CRLF]
Content-Transfer-Encoding: BASE64[CRLF]
[CRLF]
dGV4dA==[CRLF]
----
To: ana@example.com[CRLF]
Subject: =?UTF-8?B?w6k=?=[CRLF]
From: x@example.com[CRLF]
Content-Transfer-Encoding: 8bit[CRLF]
MIME-Version: 2.0[CRLF]
Content-Type: text/plain; charset=UTF-8[CRLF]
[CRLF]
é[CRLF]
----
To: ana@example.com[CRLF]
Subject: =?ISO-2022-JP?B?GyRCJUYlOSVIGyhC?=[CRLF]
MIME-Version: 1.0[CRLF]
Content-Type: text/plain; charset=ISO-2022-JP[CRLF]
Content-Transfer-Encoding: 7bit[CRLF]
[CRLF]
$B%F%9%H(B[CRLF]
----
To: ana@example.com[CRLF]
Subject: caf =?ISO-8859-1?Q?=E9?=[CRLF]
MIME-Version: 1.0[CRLF]
Content-Type: text/plain; charset=ISO-8859-1[CRLF]
Content-Transfer-Encoding: 8bit[CRLF]
[CRLF]
�[CRLF]
----

Warning: mb_send_mail(): Unsupported charset "nothing" - will be regarded as ascii in %s on line 9

Warning: mb_send_mail(): Unsupported transfer encoding "other" - will be regarded as 8bit in %s on line 9
To: ana@example.com[CRLF]
Subject: [CRLF]
Content-Type: text/plain; charset=nothing
Content-Transfer-Encoding: other[CRLF]
MIME-Version: 1.0[CRLF]
[CRLF]
[CRLF]
----
To: ana@example.com[CRLF]
Subject: [CRLF]
Content-Type: text/plain; format=flowed; charset=ISO-8859-1[CRLF]
MIME-Version: 1.0[CRLF]
Content-Transfer-Encoding: BASE64[CRLF]
[CRLF]
[CRLF]
----
mb_send_mail(): Argument #2 ($subject) must not contain any null bytes
