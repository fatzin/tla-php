<?php

declare(strict_types=1);

namespace MagicReferences;

/** Writing through a `__get` that returns a reference. */

class Bag
{
    private array $data = ['items' => [1], 'deep' => ['a' => ['b' => 1]], 'n' => 1];
    protected array $typed = [];

    public function &__get(string $name): mixed
    {
        echo "get {$name}\n";
        if ($name === 'typed') {
            return $this->typed;
        }
        return $this->data[$name];
    }

    public function show(): void
    {
        echo json_encode([$this->data, $this->typed]), "\n";
    }
}

function add(array &$list, mixed $value): void
{
    $list[] = $value;
}

function main(): void
{
    $bag = new Bag();
    $bag->items[] = 2;
    $bag->deep['a']['c'] = 3;
    $bag->typed['x'] = 'y';
    $bag->made['new'] = true;
    $bag->show();

    add($bag->items, 4);
    sort($bag->items);
    unset($bag->deep['a']['b']);
    $bag->show();

    $n = &$bag->n;
    $n = 7;
    $bag->show();
    $copy = clone $bag;
    $n = 8;
    unset($n);
    $copy->items[] = 'only here';
    $bag->show();
    $copy->show();

    foreach ($bag->items as &$item) {
        $item = "<{$item}>";
    }
    unset($item);
    $bag->show();
    $read = $bag->items;
    $read[] = 'not there';
    $bag->show();
    unset($bag->deep['none']['x'], $bag->typed['x']);
    $bag->show();
}
