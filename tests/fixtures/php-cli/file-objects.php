<?php
$t = new SplTempFileObject(); foreach (["a,b\n", "\n", "\"c d\",2\n", "last"] as $l) $t->fwrite($l);
foreach ([0, 1, 7, 8, 15] as $flags) { $t->setFlags($flags); echo "== $flags\n"; foreach ($t as $k => $v) { echo $k, ' ', json_encode($v), "\n"; } }
// PHP 8.6 says that fgetcsv() is deprecated.
$t->setFlags(0); $t->seek(2); echo $t->key(), ' ', json_encode($t->current()), "\n"; $t->rewind(); var_dump(@$t->fgetcsv(',', '"', ''), $t->eof(), $t->ftell());
echo strtok(' a b,c', ' ,'), strtok(' ,'), strtok(' ,'), var_export(strtok(' ,'), true), "\n";
$iv = str_repeat('i', 16); $tag = null; echo $c = openssl_encrypt('text', 'aes-256-cbc', str_repeat('k', 32), 0, $iv), openssl_decrypt($c, 'aes-256-cbc', str_repeat('k', 32), 0, $iv), ' ', openssl_encrypt('x', 'aes-256-gcm', str_repeat('k', 32), 0, 'nonce', $tag), bin2hex($tag), "\n";
echo (new finfo(FILEINFO_MIME_TYPE))->buffer('{"a":1}'), ' ', (new finfo(FILEINFO_MIME_TYPE))->buffer("%PDF-1.4\n"), ' ', mime_content_type(__DIR__), "\n";
$i = new SplFileInfo(__FILE__); echo $i->getType(), $i->isReadable() ? 'r' : '', $i->getSize() > 10 ? 'y' : 'n', "\n";
$r = new Random\Randomizer(); var_dump(strlen($r->getBytes(5)), $r->getInt(3, 3), count($r->shuffleArray([1])), $r->pickArrayKeys(['x' => 1], 1), RoundingMode::HalfEven);
