<?php

namespace Shop;

/** What min() and max() give of two equal values says which way PHP went: since 8.4 there is a short one. */
enum Size: int
{
    case Small = 1;
}

function pair(): array
{
    return json_decode('[1, 1.0, 0]');
}

function least(int|float ...$values): int|float
{
    return min(...$values);
}

function main(): void
{
    [$int, $float, $zero] = pair();
    $min = 'min';
    var_dump(min($int, $float), \min($int, $float), $min($int, $float), min(...[$int, $float]), min($int, $float, $float), min([$int, $float]), least($int, $float));
    var_dump(max($int, $float), \max($float, $int), max([$int, $float]));
    var_dump(max($zero, min($int, $float)), max($zero, \min($int, $float)), \max($zero, min($int, $float)), max($zero, (fn () => min($int, $float))()));
    var_dump(max($zero, min($int, $float), $zero), max(...[$zero, min($int, $float)]), abs(min($int, $float)), str_replace('x', 'y', gettype(min($int, $float))));

    // Nothing is equal to a case, or less than it.
    var_dump(Size::Small == $int, $int == Size::Small, Size::Small == '1', Size::Small < 2, $int <=> Size::Small, Size::Small <=> $int, in_array($int, [Size::Small]));
    var_dump(max(Size::Small, $int) === Size::Small, max($int, Size::Small) === $int, Size::Small == true, Size::Small == ($int === 1), !Size::Small);
    $mixed = [3, 'abc', Size::Small, 10];
    var_dump(max($mixed), min($mixed));
    [$yes, $nothing] = json_decode("[true, null]");
    var_dump(Size::Small == $yes, Size::Small == $nothing, Size::Small <=> $yes, $nothing <=> Size::Small, Size::Small <=> [], [] <=> Size::Small, Size::Small > $nothing);
}
