<?php

// An object that a method returns is gone when its last variable is, also after a closure that was made on the way is still there.

final class Told
{
    public function __construct(private string $name) {}
    public function __destruct() { echo "gone: {$this->name}\n"; }
}

final class Maker
{
    /** @var list<Closure> */
    public array $kept = [];

    public function make(string $name): Told
    {
        $length = strlen($name);
        $this->kept[] = fn (): int => $length;
        $this->kept[] = static function () use ($length): int { return $length; };
        return new Told($name);
    }

    public function pass(string $name): Told
    {
        $told = $this->make($name) ?: null;
        if ($told instanceof Told) {
            return $told;
        }
        throw new LogicException();
    }
}

$maker = new Maker();
$told = $maker->make('first');
unset($told);
echo "after the first\n";
$told = $maker->pass('second');
$told = null;
echo "after the second\n";
$maker->pass('third');
echo "after the third, with ", count($maker->kept), " closures: ", implode(', ', array_map(static fn (Closure $one) => $one(), $maker->kept)), "\n";
var_dump(set_time_limit(5), ini_set('precision', '10') !== false, ini_get('precision'));
