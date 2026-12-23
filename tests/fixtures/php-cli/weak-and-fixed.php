<?php

// A copy of a WeakMap is a map of its own, and a null in it is a value.
$map = new WeakMap();
$one = new stdClass();
$two = new stdClass();
$map[$one] = null;
$map[$two] = [1];
$copy = clone $map;
$copy[$two] = 'changed';
var_dump(count($map), count($copy), isset($map[$one]), $map[$one], $map[$two], $copy[$two]);
foreach ($map as $key => $value) {
    var_dump($key === $one, $value);
}
unset($two);
var_dump(count($map), count($copy));
try {
    $map[] = 1;
} catch (Error $error) {
    echo $error->getMessage(), "\n";
}

// A property that __get() makes when it is asked for a reference.
final class Bag
{
    private array $items = [];

    public function &__get(string $name): mixed
    {
        return $this->items[$name];
    }
}

$bag = new Bag();
$bag->list[] = 1;
$bag->list['x']['y'] = 2;
var_dump($bag->list, $bag->none);

$fixed = SplFixedArray::fromArray([1, null, 3]);
var_dump(isset($fixed[0]), isset($fixed[1]), isset($fixed[7]), empty($fixed[1]), $fixed[1] ?? 'none');
try {
    $fixed[] = 4;
} catch (Error $error) {
    echo $error->getMessage(), "\n";
}

$list = new ArrayObject(['a' => null, 'b' => 0]);
var_dump(isset($list['a']), isset($list['b']), empty($list['b']), $list['a'] ?? 'none', isset($list['c']));

// An object of a cycle, and what it makes when it goes.
final class Node
{
    public ?stdClass $other = null;

    public function __construct(private string $name)
    {
    }

    public function __destruct()
    {
        echo "{$this->name} goes\n";
        if ($this->name === 'first') {
            new Node('later');
        }
    }
}

$first = new Node('first');
$first->other = new stdClass();
$first->other->back = $first;
unset($first);
echo "waits\n";
gc_collect_cycles();
echo "end\n";

// A trace shows the arguments after the one that is refused too.
function takes(int $number, mixed $other, string ...$rest): void
{
}
foreach ([fn () => takes('a', [1], 'b', 'c'), fn () => takes(1, null, 'b', [])] as $call) {
    try {
        $call();
    } catch (TypeError $error) {
        echo $error->getTraceAsString(), "\n";
    }
}

// Both objects of a cycle are destroyed, also when the first one throws.
final class Pair
{
    public ?Pair $other = null;

    public function __destruct()
    {
        echo "one of the pair goes\n";
        throw new Exception('from a destructor');
    }
}

$pair = new Pair();
$pair->other = new Pair();
$pair->other->other = $pair;
unset($pair);
try {
    gc_collect_cycles();
} catch (Exception $exception) {
    echo $exception->getMessage(), ', after ', $exception->getPrevious()?->getMessage() ?? 'nothing', "\n";
}
