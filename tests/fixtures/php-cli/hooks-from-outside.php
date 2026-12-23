<?php

// Private properties with hooks that var_export() shows, what counts as virtual, and objects in properties
// that only the class may write.

class Hooked
{
    private int $secret { get => 5; }
    public $own { get => $this->own; }
    public $inside { get => fn () => $this->inside; }
    public $other { get => $this->own; }
    public $nothing { get {} }
}
var_export(new Hooked());
echo "\n";
foreach ((new ReflectionClass(Hooked::class))->getProperties() as $property) {
    echo $property->name, ' ', var_export($property->isVirtual(), true), "\n";
}

class Holder
{
    public private(set) object $object;

    public function __construct()
    {
        $this->object = new stdClass();
    }
}
$holder = new Holder();
$copy = &$holder->object;
$copy = null;
$holder->object->x = 1;
var_dump($holder);
