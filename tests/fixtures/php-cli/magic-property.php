<?php

// __PROPERTY__ in hooks, defaults, attributes and promoted parameters.

#[Attribute(Attribute::TARGET_ALL)] class At { function __construct(public $m) { } }
class F {
  #[At(__PROPERTY__)] public string $i = __PROPERTY__ . 'd' {
    #[At(__PROPERTY__)] get { $f = fn () => __PROPERTY__; $g = function () { return __PROPERTY__; }; var_dump(__PROPERTY__, $f(), $g()); return $this->i; }
    set(#[At(__PROPERTY__)] string $v) { $this->i = $v . __PROPERTY__; }
  }
  public $plain = __PROPERTY__, $two = [__PROPERTY__];
  const C = __PROPERTY__;
  function __construct(#[At(__PROPERTY__)] public $pro = __PROPERTY__ . '!', $not = __PROPERTY__ . '?') { var_dump($pro, $not, __PROPERTY__); }
}
$f = new F; var_dump($f->i); $f->i = 'x'; var_dump($f->i, $f->plain, $f->two, F::C);
$p = new ReflectionProperty('F', 'i');
var_dump($p->getAttributes()[0]->getArguments()[0], $p->getHook(PropertyHookType::Get)->getAttributes()[0]->getArguments()[0], $p->getHook(PropertyHookType::Set)->getParameters()[0]->getAttributes()[0]->getArguments()[0]);
var_dump((new ReflectionProperty('F', 'pro'))->getAttributes()[0]->getArguments());
