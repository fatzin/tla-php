<?php

// What PHP calls a class without a name, and where it shows the whole of it.

interface I
{
}
#[AllowDynamicProperties]
class Base
{
}
$p = new class extends Base implements I
{
    public $q = 1;
    private $priv = 2;
    private const C = 1;
    static $s = 3;
    function f(int $x)
    {
        return debug_backtrace(0)[0]['class'];
    }
    function t()
    {
        throw new Exception('t');
    }
    private function no()
    {
    }
    function name()
    {
        return [static::class, self::class, __CLASS__, get_called_class(), __METHOD__];
    }
};
$c = get_class($p);
print_r($p);
var_export($p);
echo "\n";
var_dump($p);
var_dump([$p]);
var_dump((array) $p === []);
var_dump($p->f(1), $p->name());
var_dump(class_exists($c), $p instanceof $c, (new $c())->q, $c::$s, is_a($p, $c), get_class_methods($c), get_parent_class($p), class_implements($p));
try {
    $p->t();
} catch (Exception $e) {
    echo $e->getTraceAsString(), "\n";
    var_dump($e->getTrace()[0]['class']);
}
$tries = [fn() => $p->f('x'), fn() => $p->f(), fn() => $p->no(), fn() => $p->zip(), fn() => $c::zip(), fn() => $p->priv, fn() => $c::C, fn() => $c::D, fn() => $c::$zz, fn() => (string) $p, fn() => $p(), fn() => $p[0], fn() => strlen($p), fn() => $p + 1, fn() => new DateTime($p), fn() => serialize($p), fn() => $p->nope, fn() => (int) $p, fn() => (fn(int $a) => 1)($p), fn() => (fn(): int => $p)(), fn() => clone $p, fn() => call_user_func([$p, 'no']), fn() => array_map([$p, 'zip'], [1]), fn() => iterator_to_array($p), fn() => foo(...$p), fn() => throw new $c(), fn() => $p->f(...)->bindTo(new stdClass()), fn() => constant("{$c}::NO")];
foreach ($tries as $i => $try) {
    echo $i, ' ';
    try {
        $r = $try();
        echo "ok\n";
    } catch (Throwable $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
echo (new ReflectionClass($p))->getName(), "\n", (new ReflectionClass($p))->getShortName(), "\n";
var_dump((new ReflectionClass($c))->isAnonymous(), (new ReflectionObject($p))->inNamespace());
echo json_encode([$c]), "\n";
set_exception_handler(function ($e) use ($c) {
    echo get_class($e), $e->getMessage(), "\n";
    throw new Exception("last {$c} end");
});
$p->t();
