<?php

use BcMath\Number;
use Random\Engine\Mt19937;
use Random\Engine\PcgOneseq128XslRr64;
use Random\Engine\Xoshiro256StarStar;
use Random\IntervalBoundary;
use Random\Randomizer;

final class Constant implements Random\Engine
{
    public int $calls = 0;

    public function generate(): string
    {
        $this->calls++;
        return "abcdefgh";
    }
}
function tell(callable $do): void
{
    try {
        var_dump($do());
    } catch (Throwable $error) {
        echo get_class($error), ': ', $error->getMessage(), "\n";
    }
}

$randomizer = new Randomizer(new Mt19937(42));
var_dump($randomizer->getInt(1, 1000), $randomizer->nextInt(), $randomizer->shuffleArray(['a', 'b', 'c', 'd']), $randomizer->pickArrayKeys(['x' => 1, 'y' => 2, 'z' => 3], 2));
var_dump($randomizer->getFloat(0, 5, IntervalBoundary::ClosedClosed), $randomizer->getBytesFromString('abc', 8), bin2hex($randomizer->getBytes(4)));
$copy = unserialize(serialize($randomizer));
var_dump($copy->getInt(1, 100) === $randomizer->getInt(1, 100));
$engine = new Constant();
$own = new Randomizer($engine);
var_dump($own->getBytes(5), $own->engine === $engine, $engine->calls, $own->shuffleArray([1, $engine, 3])[1] instanceof Constant);
foreach ([new PcgOneseq128XslRr64(1), new Xoshiro256StarStar(1)] as $one) {
    echo bin2hex($one->generate()), ' ', json_encode($one->__serialize()), "\n";
}
tell(fn () => $randomizer->getInt(5, 1));
tell(fn () => clone $randomizer);
tell(fn () => serialize(new Random\Engine\Secure()));
mt_srand(3);
echo mt_rand(), ' ', rand(1, 6), ' ', random_int(4, 4), "\n";

$number = new Number('1.50');
$sum = $number + 2;
var_dump($sum, -$number, $sum > $number, $number == '1.5', (bool) new Number(0), "{$sum}", $number->value, $number->scale);
$number++;
echo $number, ' ', $number ** 2, ' ', $number / 3, ' ', '7' % new Number(4), ' ', pow($number, 2), "\n";
var_dump($number <=> 3, max(1, 2), unserialize(serialize($number)), $number->round(0), $number->compare('2.5'));
tell(fn () => $number / 0);
tell(fn () => $number + 'abc');
tell(fn () => $number + []);
tell(function () use ($number) { $number->value = '3'; });
tell(fn () => new Number('1x'));
