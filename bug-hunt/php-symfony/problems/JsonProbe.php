<?php
use TlaPhp\Php\Attribute\Invariant;

final class JsonProbe
{
    private \Closure $keep;
    private bool $shown = false;
    public function __construct() { $this->keep = fn () => 1; }

    public function show(): void
    {
        $this->shown = true;
        throw new \Error(json_encode(['a' => 1, 'b' => [1, 2], 'c' => null, 'd' => 1.0, 'e' => "é", 'f' => 0.1 + 0.2, 'g' => '/x', 'h' => 'q"t']));
    }

    #[Invariant] public function ok(): bool { return true; }
}
