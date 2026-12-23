<?php
// Workflow's MethodMarkingStore uses ReflectionMethod and ReflectionProperty.
final class Reflect
{
    public int $x = 0;
    private bool $isPublic = false;
    public function look(): void { $this->isPublic = (new \ReflectionProperty($this, 'x'))->isPublic(); }
}
