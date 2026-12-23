<?php
$m = new MultipleIterator();
$i = new ArrayIterator([1, 2]);
foreach ([fn() => $m[$i] = 1, fn() => isset($m[$i]), fn() => $m[$i], fn() => $m[] = $i, fn() => $m[new stdClass] = 1, fn() => $m['x'], function () use ($m, $i) { unset($m[$i]); }, fn () => $m->countIterators(), fn() => empty($m[$i])] as $n => $f) { try { echo $n, ' '; var_dump($f()); } catch (Throwable $e) { echo get_class($e), ' ', $e->getMessage(), "\n"; } }
$s = new SplObjectStorage; $o = [new stdClass, new stdClass, new stdClass, new stdClass]; foreach ($o as $k => $x) $s[$x] = $k;
foreach ($s as $k => $x) { echo $k, $s->getInfo(), ' '; if ($k == 1) unset($s[$x]); } echo "\n";
$s->rewind(); $s->next(); $s->offsetUnset($o[3]); echo $s->key(), $s->getInfo(), "\n";
$s->rewind(); $s->next(); $c = clone $s; echo $c->key(), $s->key(), json_encode($c->valid()), $c->getInfo(), "\n";
echo $s->count(COUNT_RECURSIVE), "\n";
foreach ([new ArrayObject([1, 2], 3), new ArrayObject(new ArrayObject([5])), new SplStack, new SplQueue, $s] as $x) { if ($x instanceof SplDoublyLinkedList) { $x[] = 5; $x[] = $o[0]; $x[] = $o[0]; } echo $t = $x->serialize(), "\n"; $y = (new ReflectionClass($x))->newInstanceWithoutConstructor(); $y->unserialize($t); var_dump($y); echo $y->serialize() === $t ? "same\n" : "other\n"; }
foreach (['', 'x', 'x:', 'x:i:0', 'x:i:0;', 'x:i:0;a:0:{}', 'x:i:0;a:0:{};m', 'x:i:0;a:0:{};m:a:0:{}', 'x:i:0;i:5;', 'x:b:1;', 'x:i:16777216;m:a:0:{}', 'x:i:1;O:8:"stdClass":0:{};m:a:0:{}', 'x:i:1;O:8:"stdClass":0:{},i:5;;m:a:0:{}', 'x:i:-1;', 'i:0;', 'i:0;:i:5;', 'i:0;:i:5;x', 'i:0;:', 'i:0;:i'] as $t) foreach (['ArrayObject', 'SplObjectStorage', 'SplDoublyLinkedList'] as $c) { try { $y = new $c; $y->unserialize($t); echo "$c $t: ", $y->serialize(), "\n"; } catch (Throwable $e) { echo "$c $t: ", get_class($e), ' ', $e->getMessage(), "\n"; } }
class H extends SplObjectStorage { function getHash($o): string { echo 'h'; return get_class($o); } }
$h = new H; $h[$o[0]] = 1; $h[$o[1]] = 2; echo count($h), $h[$o[2]], json_encode(isset($h[$o[3]])), "\n"; $h->removeAll($s); echo count($h), "\n"; $h->addAll($s); echo count($h), "\n"; $h->removeAllExcept($s); echo count($h), "\n";
