<?php

declare(strict_types=1);

namespace UnsetProperties;

/** A property that was unset is filled in by __get when someone asks, as constraints of Symfony and proxies do. */
class Late
{
    public ?array $groups;
    public int $n = 1;
    public readonly int $once;

    public function __construct()
    {
        unset($this->groups, $this->n);
    }
    public function __get(string $name): mixed
    {
        echo "get {$name}\n";
        if ($name === 'groups') {
            $this->groups = ['Default'];
        }
        return $this->$name ?? 0;
    }
    public function __set(string $name, mixed $value): void
    {
        echo "set {$name}\n";
        $this->$name = $value;
    }
    public function __isset(string $name): bool
    {
        echo "isset {$name}\n";
        return $name === 'groups';
    }
}

/** Without magic methods it is as if it never had a value. */
class Plain
{
    public int $n = 1;
    public function drop(): void { unset($this->n); }
}

function main(): void
{
    $late = new Late();
    echo json_encode([$late->groups, $late->groups]), "\n";
    $late->n = 4;
    echo $late->n, ' ', json_encode(isset($late->groups)), "\n";
    $other = new Late();
    echo json_encode([isset($other->groups), isset($other->n), $other->groups ?? 'none', $other->n ?? 'none']), "\n";
    $copy = clone new Late();
    echo json_encode($copy->n), "\n";
    $plain = new Plain();
    $plain->drop();
    echo json_encode(isset($plain->n)), "\n";
    try {
        echo $plain->n;
    } catch (\Error $error) {
        echo $error->getMessage(), "\n";
    }
    $plain->n = 7;
    echo $plain->n, "\n";
}
