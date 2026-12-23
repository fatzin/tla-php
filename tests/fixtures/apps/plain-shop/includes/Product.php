<?php

/** A row of the table, which PDO makes and fills. */
class Product
{
    public int $id;
    protected ?string $name = null;
    private float $price = 0.0;
    public readonly string $stock;
    /** @var array<string, mixed> what the class has no property for */
    private array $more = [];

    public function __construct(public string $made = 'before', public ?string $seen = null)
    {
        $this->seen = "{$this->name}";
    }

    public function __set(string $name, mixed $value): void
    {
        $this->more[$name] = $value;
    }

    public function show(): array
    {
        return get_object_vars($this);
    }
}
