<?php

class A
{
    private static $a = 'a';
    private static $b = 'b';
    public static $c = 'c';
    protected static $d = 'd';
    public $own = 1;

    function look()
    {
        var_dump($this->a, $this->b, $this->c, $this->own);
    }
}
class B extends A
{
    private static $a = 'a1';
    public static $b = 'b1';
}
(new B())->look();
$a = new A();
$a->look();
var_dump($a->c, isset($a->c), empty($a->c), isset($a->a));
foreach (['d', 'a'] as $name) {
    try {
        var_dump($a->$name);
    } catch (Error $e) {
        echo $e->getMessage(), "\n";
    }
}
$a->c = 5;
var_dump($a, A::$c);

// Text that was changed by hand.
$name = "\0*\0";
foreach (['code";a:0:{}', 'code";i:7;', 'code";d:1.5;'] as $value) {
    $e = unserialize('O:9:"Exception":1:{s:7:"' . $name . $value . '}');
    var_dump($e->getCode(), $e->getMessage(), $e->getLine(), count($e->getTrace()));
}
$e = unserialize('O:5:"Error":1:{s:10:"' . $name . 'message";a:0:{}}');
var_dump($e->getMessage());
unserialize('O:9:"Exception":1:{s:7:"' . $name . 'line";s:1:"3";}');
