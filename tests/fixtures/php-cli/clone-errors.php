<?php
class X extends RuntimeException { }
class H { public $e; public $s = 'a'; public function cp() { try { $this->e = clone $this->e; } catch (Throwable $t) { echo get_class($t), $t->getMessage(), "\n"; } } }
$h = new H; $h->e = new X('a'); $h->cp();
trait T { public function cp() { $c = clone $this; foreach (get_object_vars($this) as $p => $v) { if (is_object($v)) { try { $c->{$p} = clone $v; } catch (Throwable $t) { echo get_class($t), $t->getMessage(), "\n"; } } } } }
class G { use T; private $e; private $o; function __construct() { $this->e = new X('b'); $this->o = new ArrayObject([1]); } }
(new G)->cp();
var_dump((new ReflectionClass('X'))->isCloneable());
