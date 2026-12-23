<?php

declare(strict_types=1);

namespace Casts;

abstract class Base
{
    public int $first = 1;
    protected array $kept = ['a' => 1];
    private string $secret = 'base';

    public function reveal(): string { return $this->secret; }
}

final class Item extends Base
{
    private ?Item $next = null;
    public int $late;
    protected static int $count = 0;

    public function __construct(private readonly string $name, protected float $price = 1.5) {}
    public function fill(): static { $this->late = 5; return $this; }
}

final class Bag
{
    private array $all = [];
    public ?int $n = 0;
    public $any = null;

    public function initialize(array &$all): void { $this->all = &$all; $this->all['new'] = []; }
    public function add(string $value): void { $this->all['new'][] = $value; }
    public function bindNumber(?int &$n): void { $this->n = &$n; }
    public function bindAny(&$any): void { $this->any = &$any; }
    public function get(): array { return $this->all; }
}

function show(mixed $value): string
{
    return str_replace("\0", '~', json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
}

function main(): void
{
    $array = (array) new Item('x');
    foreach ($array as $key => $value) {
        echo str_replace("\0", '~', (string) $key), ' = ', show($value), "\n";
    }
    echo $array["\0*\0price"], $array["\0Casts\\Item\0name"], $array["\0" . Base::class . "\0secret"], "\n";
    echo implode(',', array_map(fn ($key) => str_replace("\0", '~', $key), array_keys((array) (new Item('y'))->fill()))), "\n";
    $object = new \stdClass();
    $object->b = 1;
    $object->{'5'} = 2;
    echo (array) $object === ['b' => 1, 5 => 2] ? 'same' : 'different', "\n";
    echo count((array) fn () => 1), "\n";

    $session = ['old' => ['z']];
    $bag = new Bag();
    $bag->initialize($session);
    $bag->add('m');
    $session['later'] = true;
    echo show($bag->get()), show($session), "\n";
    $other = new Bag();
    $other->initialize($session);
    $other->add('n');
    echo show($bag->get()), "\n";
    $copy = clone $bag;
    $copy->add('through the copy');
    echo show($session), "\n";
    $n = 4;
    $bag->bindNumber($n);
    $n++;
    $bag->n += 2;
    echo $n, $bag->n, "\n";
    $any = 'text';
    $bag->bindAny($any);
    $any = [1];
    $bag->any[] = 2;
    echo show($any), "\n";
    unset($any);
    $bag->any = null;
    echo show($bag->any), "\n";

    echo strspn('abcabx', 'abc'), strcspn('hello world', ' '), strspn('foo', 'o', 1, 1), "\n";
}
