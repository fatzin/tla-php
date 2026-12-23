<?php

// A generator that is dropped inside of finally, what finally does to a returned reference, constants without
// references, and a dynamic property with the name of a private one.

function failing()
{
    try {
        throw new Exception('first');
    } finally {
        try {
            throw new Exception('second');
        } finally {
            try {
                yield 1;
            } finally {
                echo "innermost\n";
            }
        }
    }
}
try {
    failing()->rewind();
} catch (Exception $e) {
    echo $e->getMessage(), ' after ', $e->getPrevious()?->getMessage(), "\n";
}

function quiet()
{
    try {
        throw new Exception('never seen');
    } finally {
        yield 1;
    }
}
quiet()->rewind();
echo "nothing\n";

function &place()
{
    $a = 1;
    try {
        return $a;
    } finally {
        $a = 2;
    }
}
var_dump(place());

$list = [1, [2]];
$inner = &$list[1];
define('KEPT', $list);
$inner[] = 3;
var_dump(KEPT);
$round = [];
$round[] = &$round;
try {
    define('ROUND', $round);
} catch (ValueError $e) {
    echo $e->getMessage(), "\n";
}

class Before
{
    private $name = 'private';

    public function show(): void
    {
        foreach ($this as $key => $value) {
            echo "{$key}: {$value}\n";
        }
        var_dump(get_object_vars($this));
    }
}
#[AllowDynamicProperties]
class After extends Before {}
$after = new After();
$after->name = 'dynamic';
$after->show();
