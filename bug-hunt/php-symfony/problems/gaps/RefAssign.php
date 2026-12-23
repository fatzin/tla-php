<?php
// FlashBag::initialize(array &$flashes) and AttributeBag::initialize(): "$this->flashes = &$flashes".
final class RefAssign
{
    private array $flashes = [];
    private int $n = 0;
    public function initialize(#[\TlaPhp\Php\Attribute\Values([[]])] array &$flashes): void { $this->flashes = &$flashes; }
    public function bump(): void { $this->n++; }
}
