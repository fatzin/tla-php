<?php
class C extends ArrayObject { public function __construct(private string $n, array $in = []) { parent::__construct($in); } }
class D extends ArrayObject { private $z = 1; }
class E extends ArrayObject { }
foreach ([new C('x', ['a']), new D(['a']), new E(['a']), new ArrayObject(['a'])] as $c) { $it = $c->getIterator(); echo $c::class, ' ', var_export($it->valid(), true), ' ', count($it), "\n"; }
$d = unserialize(serialize(new E(['a']))); var_dump($d);
$c = new C('x', ['a', 'k' => new E([1])]); $c->setFlags(0); echo serialize($c), "\n"; $d = unserialize(serialize($c)); var_dump($d == $c); echo serialize($d), "\n"; echo serialize(new ArrayIterator([1])), "\n"; var_dump((array) $d);
$c = clone $d; $c[] = 5; var_dump(count($d), count($c));
