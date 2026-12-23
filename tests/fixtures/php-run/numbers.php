<?php

use BcMath\Number;

final class Price
{
    public function __construct(public readonly Number $amount = new Number('0.50'), public ?Number $tax = null)
    {
    }

    public function plus(Number|string|int $other): static
    {
        return new static($this->amount + $other, $this->tax);
    }
}

enum Level: string
{
    case Low = '1.0';
}

function show(mixed ...$values): void
{
    echo implode(', ', array_map(static fn (mixed $value) => $value instanceof Number ? "{$value->value} ({$value->scale})" : var_export($value, true), $values)), "\n";
}

function tell(callable $do): void
{
    try {
        show($do());
    } catch (Throwable $error) {
        echo get_class($error), ': ', $error->getMessage(), "\n";
    }
}

function main(): void
{
    $a = new Number('19.990');
    $b = new Number(3);
    show($a + $b, $a - '0.01', 2 * $a, $a / $b, '7.5' % $b, $b ** 3, -$a, +$a, $a <=> '19.99', $a == '19.99', $a === clone $a, $a > $b, (bool) new Number('0.00'));
    show($a->add($b, 1), $a->sub('1.999', 0), $a->mul(2), $a->div(7), $a->div(7, 2), $a->mod('6.5'), ...$a->divmod($b));
    show($b->pow(-2, 3), $b->powmod(5, 7), $b->sqrt(), $a->floor(), $a->ceil(), $a->round(), $a->round(1, RoundingMode::TowardsZero), $a->compare('20'));
    foreach (RoundingMode::cases() as $mode) {
        show($mode->name, (new Number('-2.5'))->round(0, $mode), (new Number('1.005'))->round(2, $mode));
    }
    $old = $a;
    $a++;
    $a += '0.0001';
    $a **= 2;
    show($old, $a, $a--, --$a);
    $price = new Price();
    show($price->amount, $price->plus(1)->amount, $price->plus('0.25')->amount, $price->tax?->value, (new Price(tax: $b))->tax);
    show($price == new Price(new Number('0.5')), $price <=> new Price(new Number('0.500')), $price == new Price(new Number(1)), [[$b], 1] == [['3.00'], 1], [$b] <=> [4]);
    $list = [new Number('2.50'), '10', 3, new Number('2.5'), new Number('-1')];
    show(max($list), min($list), in_array('2.500', $list), array_search(3, $list), implode('|', $list), count(array_unique($list)));
    sort($list);
    echo json_encode($list), "\n", json_encode($price), ' ', var_export($b, true), ' ', print_r($b, true), serialize([$b, $b, $old]), "\n";
    [$first, $second] = unserialize(serialize([$b, $b]));
    show($first, $first === $second, $first == $b);
    foreach ((array) $old as $name => $value) {
        echo "{$name}: {$value} ", isset($old->$name) ? 'set ' : 'not set ';
    }
    echo isset($old->other) ? 'other' : 'no other', ' ', "{$old}", ' ', 'a' . $old, ' ', strlen($old), ' ', number_format((float) (string) $old, 1), ' ', gettype($old), ' ', get_debug_type($old), ' ', $old instanceof Stringable ? 'text' : '', "\n";
    show(match (true) { $b == 3 => 'three', default => 'other' });
    switch ($old) {
        case '19.99':
            echo "the same amount\n";
            break;
        default:
            echo "another\n";
    }
    tell(fn () => $b / 0);
    tell(fn () => $b % '0.0');
    tell(fn () => $b + 'abc');
    tell(fn () => 'x' . 1 - $b);
    tell(fn () => $b + []);
    tell(fn () => $b & 1);
    tell(fn () => new Number('1e3'));
    tell(fn () => new Number(Level::Low));
    tell(fn () => $b->add(1, -1));
    tell(fn () => $b->add(new Price()));
    tell(fn () => (new Number(-1))->sqrt());
    tell(fn () => $b->pow('1.5'));
    tell(fn () => (new Number(0))->pow(-1));
    tell(fn () => $b->powmod(-1, 5));
    tell(fn () => $b->nothing());
    tell(fn () => round($b, 1));
    tell(function () use ($b) { $b->value = '4'; });
    tell(function () use ($b) { $b->scale++; });
    tell(function () use ($b) { unset($b->value); });
    tell(function () use ($b) { $b->other = 1; });
    tell(function () use ($b) { $b->__construct(4); });
    show($b);

    // Values without an order: rsort() turns the answer of sort() round.
    $mixed = [1, "abc", new Number(100), 0, new Number("0.5")];
    rsort($mixed);
    echo implode(" ", $mixed), "\n";
    asort($mixed);
    echo json_encode($mixed), "\n";
    echo max($mixed), ' ', min($mixed), ' ', max(...array_values($mixed)), ' ', min(...array_values($mixed)), "\n";
    echo max(new Number('1.0'), new Number('1.00')), ' ', max([new Number('1.0'), new Number('1.00')]), ' ', min(new Number('1.0'), new Number('1.00')), "\n";
    tell(fn () => (new Number(1))->div(new Price(), scale: 2));
    [$one, $same] = [new Number('1.0'), new Number('1.00')];
    echo min($one, $same), ' ', min([$one, $same]), ' ', min($one, $same, $same), ' ', max($one, $same), ' ', call_user_func('min', $one, $same), "\n";
    [$int, $float] = json_decode("[1, 1.0]");
    var_dump(min($int, $float), max($float, $int), min([$int, $float]), Level::Low == 1, Level::Low == "1.0", max(Level::Low, $one) === $one, in_array($int, [Level::Low, $one]));
}
