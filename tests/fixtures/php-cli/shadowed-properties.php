<?php

// A private property of a parent and one of its child with the same name.

class T
{
    private $prop = "T";
    protected $q = 1;
    function run()
    {
        foreach ($this as $k => $v) {
            echo "{$k} => {$v}\n";
        }
        var_dump(get_object_vars($this));
    }
}
class T2 extends T
{
    public $prop = "T2";
    protected $q = 2;
    private $z = 3;
}
class T3 extends T
{
    private $prop = 'T3';
}
(new T2())->run();
(new T3())->run();
foreach (new T2() as $k => $v) {
    echo "{$k} => {$v}\n";
}
var_dump(new T3(), (array) new T2());
class H
{
    private $_p = 1;
    public $v {
        &get => $this->_p;
    }
    public $w {
        get => $this->_p + 1;
    }
    public $b = 3 {
        get => $this->b;
    }
}
$h = new H();
$r =& $h->v;
$r = 42;
var_dump($h, $h->w);
gc_disable();
var_dump(gc_enabled());
gc_enable();
var_dump(gc_enabled());
