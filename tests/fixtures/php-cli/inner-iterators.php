<?php
class I extends ArrayIterator { function hi($a) { echo __METHOD__, $a, "\n"; return $this; } private function priv() {} static function st() { return 'st'; } }
$in = new I([1, [2, 3]]);
foreach ([new CachingIterator($in), new IteratorIterator($in), new IteratorIterator(new LimitIterator($in)), new RecursiveIteratorIterator(new RecursiveArrayIterator([1, [2]]))] as $o) {
foreach ([fn() => get_class($o->hi(1)), fn() => $o->nope(), fn() => $o->priv(), fn() => $o->st(), fn() => $o->count(), fn() => method_exists($o, 'hi'), fn() => is_callable([$o, 'hi']), fn() => call_user_func([$o, 'hi'], 2) === $in, fn() => $o::nope(), fn() => $o->getFlags()] as $k => $f) { try { echo $k, ' '; var_dump($f()); } catch (Throwable $e) { echo get_class($e), ' ', $e->getMessage(), "\n"; } }
}
