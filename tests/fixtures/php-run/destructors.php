<?php

declare(strict_types=1);

namespace Destructors;

/** When PHP calls a destructor: as soon as nothing refers to the object. */

final class Lock
{
    public static array $held = [];
    public ?Lock $inner = null;

    public function __construct(public readonly string $name, bool $fails = false)
    {
        if ($fails) {
            throw new \RuntimeException("no {$name}");
        }
    }

    public function acquire(): bool
    {
        if (isset(self::$held[$this->name])) {
            return false;
        }
        self::$held[$this->name] = true;
        return true;
    }

    public function me(): static
    {
        return $this;
    }

    public function __clone()
    {
        echo "clone {$this->name}\n";
    }

    public function __destruct()
    {
        unset(self::$held[$this->name]);
        echo "free {$this->name}\n";
    }
}

final class Service
{
    private ?Lock $lock = null;

    public function kept(): void
    {
        $this->lock = new Lock('kept');
        echo "in kept\n";
    }

    public function drop(): void
    {
        $this->lock = null;
        echo "in drop\n";
    }

    public function local(): string
    {
        $lock = new Lock('local');
        $lock->acquire();
        return 'returned ' . count(Lock::$held);
    }

    public function throws(): void
    {
        $lock = new Lock('thrown');
        throw new \LogicException('out');
    }
}

function take(Lock $lock): string
{
    return $lock->name;
}

function lines(): \Generator
{
    $lock = new Lock('generator');
    yield 1;
    yield 2;
    echo "end of generator\n";
}

function main(): void
{
    // Freed at once: the second one gets it.
    echo json_encode([(new Lock('a'))->acquire(), (new Lock('a'))->acquire()]), "\n";
    if ((new Lock('b'))->acquire()) {
        echo 'held ', json_encode(Lock::$held), "\n";
    }

    $lock = new Lock('c');
    echo json_encode([$lock->acquire(), (new Lock('c2'))->acquire()]), "\n";
    $lock = new Lock('d');
    echo "after assignment\n";
    $other = $lock;
    $lock = null;
    echo "one left\n";
    unset($other);
    echo "none left\n";

    $service = new Service();
    echo $service->local(), ' ', count(Lock::$held), "\n";
    $service->kept();
    $service->drop();
    try {
        $service->throws();
    } catch (\LogicException $error) {
        echo "caught {$error->getMessage()}\n";
    }
    try {
        new Lock('failed', true);
    } catch (\RuntimeException $error) {
        echo "caught {$error->getMessage()}\n";
    }

    echo take(new Lock('argument')), "\n";
    $list = [new Lock('x'), new Lock('y')];
    array_shift($list);
    echo "shifted\n";
    $list = [];
    echo "emptied\n";

    $outer = new Lock('outer');
    $outer->inner = new Lock('inner');
    $outer = null;
    echo "both gone\n";

    $copy = clone (new Lock('copied'));
    echo "copied\n";
    unset($copy);

    $free = function () {
        $captured = new Lock('captured');
        return fn () => $captured->name;
    };
    $name = $free();
    echo $name(), "\n";
    $name = null;
    echo "closure gone\n";

    foreach ([new Lock('loop 1'), new Lock('loop 2')] as $one) {
        echo "round {$one->name}\n";
    }
    echo "after loop\n";
    unset($one);

    foreach (lines() as $line) {
        echo "line {$line}\n";
    }
    echo "after generator\n";
    echo (new Lock('chained'))->me()->me()->name, "\n";
    echo "end\n";
}
