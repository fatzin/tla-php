<?php
// References to elements of objects, and what PHP says of generators and fibers that are used wrongly.
set_error_handler(function (int $level, string $message) { echo "[$level] $message\n"; return true; });
function attempt(string $what, callable $run): void
{
    echo $what, ': ';
    try {
        $run();
        echo "ok\n";
    } catch (Throwable $error) {
        echo get_class($error), ': ', $error->getMessage(), "\n";
    }
}
class Shelf implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { return true; }
    public function offsetGet(mixed $key): mixed { return 5; }
    public function offsetSet(mixed $key, mixed $value): void { echo 'set '; }
    public function offsetUnset(mixed $key): void {}
}
attempt('ArrayObject', function () { $list = new ArrayObject(['x' => 5]); $value = 1; $list['x'] = &$value; $list['y'] = &$value; $value = 2; echo json_encode($list), ' '; });
attempt('append', function () { $list = new ArrayObject(); $value = 1; $list[] = &$value; });
attempt('Shelf', function () { $shelf = new Shelf(); $value = 1; $shelf['x'] = &$value; });
attempt('WeakMap', function () { $map = new WeakMap(); $key = new stdClass(); $map[$key] = 1; $value = 1; $map[$key] = &$value; $value = 2; echo $map[$key], ' '; });
attempt('SplFixedArray', function () { $list = new SplFixedArray(1); $value = 1; $list[0] = &$value; });

function count_(): Generator { yield 1; throw new Exception('broken'); }
function pass(Generator $from): Generator { yield from $from; }
attempt('suspend', fn () => Fiber::suspend());
attempt('aborted', function () {
    $from = count_();
    try {
        foreach ($from as $_);
    } catch (Exception) {
    }
    pass($from)->current();
});
var_dump(WeakReference::create($kept = new ArrayObject()));
foreach (['Generator', 'WeakMap', 'SplDoublyLinkedList'] as $class) {
    $methods = get_class_methods($class);
    sort($methods);
    echo $class, ' ', implode(' ', $methods), "\n";
}
