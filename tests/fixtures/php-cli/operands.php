<?php

function text(int|string $value): void
{
    var_dump($value);
}
text(1.0);
text(1.5);
text(1e30);

function yes(int|bool $value): void
{
    var_dump($value);
}
yes(2.5);

$object = new stdClass();
$array = [];
foreach (['[] * $object', '$array * $object', '5 | $array', '"abc" + $object', '"5 x" - $object', 'true + $object', '$object + false', '[] + $object', '"a" ^ $array'] as $code) {
    try {
        eval("{$code};");
    } catch (Error $error) {
        echo $code, ': ', $error->getMessage(), "\n";
    }
}

// Values that hold themselves.
$round = [&$round];
$left = new stdClass();
$left->self = $left;
$right = new stdClass();
$right->self = $right;
foreach ([fn () => $round === [[]], fn () => $left == $right, fn () => $left <=> $right] as $compare) {
    try {
        var_dump($compare());
    } catch (Error $error) {
        echo $error->getMessage(), "\n";
    }
}

foreach (['x', '0', 1] as $key) {
    $text = 'test';
    try {
        unset($text[$key]['b']['c']);
        echo "nothing\n";
    } catch (Error $error) {
        echo $error->getMessage(), "\n";
    }
}
$text = 'test';
try {
    $text[0]->name = 1;
} catch (Error $error) {
    echo $error->getMessage(), "\n";
}
try {
    unset($text[0]->name);
} catch (Error $error) {
    echo $error->getMessage(), "\n";
}

if (count($array) === 0) {
    // PHP does not know this one when it reads the call below.
    function first(array &$items): void
    {
        $items[] = 1;
    }
}
function given(): void
{
    try {
        first(func_get_args()[0]);
    } catch (Error $error) {
        echo $error->getMessage(), "\n";
    }
}
given([]);

function hidden(): void
{
    unset($_SERVER);
    var_dump(isset($_SERVER));
}
hidden();

// A method of the parent sees the property of the object, not its own static one.
class Outer
{
    private static $name = 'static';

    public function put(): void
    {
        $this->name = 'own';
        var_dump(self::$name);
    }
}
final class Inner extends Outer
{
    public $name;
}
$inner = new Inner();
$inner->put();
var_dump($inner);

// The left one is converted before the right one is refused.
foreach (['1.5', 1.5, '2.0', '-690.59', '1e30'] as $left) {
    foreach ([fn ($a, $b) => $a ^ $b, fn ($a, $b) => $a << $b, fn ($a, $b) => $a % $b, fn ($a, $b) => $a * $b] as $do) {
        try {
            $do($left, new stdClass());
        } catch (TypeError $error) {
            echo $error->getMessage(), "\n";
        }
    }
}

// The object that a failed statement made goes while PHP is still in that line.
final class Made
{
    public function __destruct()
    {
        debug_print_backtrace();
    }
}
Missing::$value = new Made();
