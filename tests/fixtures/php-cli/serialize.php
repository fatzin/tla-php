<?php

// serialize() and unserialize() with all that they find wrong.

class Point
{
    public int $x = 1;
    protected ?string $name = null;
    private array $list = [];
    public $free;
}

class Old implements Serializable
{
    public function __construct(public mixed $data = null) {}
    public function serialize() { echo "writes\n"; return $this->data === 'none' ? null : serialize($this->data); }
    public function unserialize(string $text) { echo "reads {$text}\n"; $this->data = unserialize($text); }
}

class Bad implements Serializable
{
    public function serialize() { return 5; }
    public function unserialize(string $text) {}
}

class Sleepy
{
    public $a = 1;
    protected $b = 2;
    private $c = 3;
    public int $typed;
    public static $names = ['a', 'b', 'c'];
    public function __sleep() { return self::$names; }
    public function __wakeup() { echo "awake\n"; }
}

class Modern
{
    public function __construct(public array $all = []) {}
    public function __serialize(): array { return $this->all; }
    public function __unserialize(array $data): void { echo "gets ", count($data), "\n"; $this->all = $data; }
}

class Leaves
{
    public $v = 1;
    public function __wakeup() { throw new Exception('no'); }
    public function __destruct() { echo "gone\n"; }
}

enum Suit: string { case Hearts = 'h'; case Spades = 's'; const Wild = self::Spades; }

function show(string $text, array $options = []): void
{
    echo '--- ', str_replace("\0", '~', $text), "\n";
    try {
        $value = unserialize($text, $options);
        ob_start();
        var_dump($value);
        echo preg_replace('/(?<=\))#\d+/', '#N', ob_get_clean());
    } catch (Throwable $error) {
        echo $error::class, ': ', $error->getMessage(), "\n";
    }
}

echo $text = serialize(new Point), "\n";
show($text);
show('O:5:"Point":1:{s:1:"x";s:1:"a";}');
show('O:5:"Point":1:{s:1:"x";i:7;}');
show('O:5:"Point":2:{s:1:"x";i:7;s:4:"free";R:2;}');
show('O:5:"Point":2:{s:1:"x";i:7;s:4:"name";R:2;}');
show('O:5:"Point":1:{s:5:"other";i:7;}');
show('O:5:"Point":1:{i:5;i:7;}');
show("O:5:\"Point\":1:{s:7:\"\0*\0name\";s:1:\"n\";}");
show('O:5:"Point":1:{s:1:"x"');
show('O:5:"Point":2:{s:1:"x";i:7;}');
show('O:5:"Point"');
show('O:5:"Point":x');
show('O:5:"Point":1:[');
show('O:6:"Point":1:{}');
show('O:4:"None":2:{s:1:"a";i:1;s:4:"' . "\0*\0" . 'b";N;}');
show('O:4:"None":0:{}', ['allowed_classes' => ['Point']]);
show('O:5:"Point":0:{}', ['allowed_classes' => false]);
show('O:5:"POINT":0:{}', ['allowed_classes' => ['pOint']]);
show('i:1;', ['allowed_classes' => 1]);
show('i:1;', ['allowed_classes' => [new stdClass]]);
show('i:1;', ['allowed_classes' => [1]]);
show('i:1;', ['max_depth' => 'a']);
show('i:1;', ['max_depth' => -1]);
show('a:1:{i:0;a:1:{i:0;a:0:{}}}', ['max_depth' => 1]);
show('a:1:{i:0;a:1:{i:0;O:8:"stdClass":0:{}}}', ['max_depth' => 2]);
show('O:8:"stdClass":1:{s:1:"a";O:8:"stdClass":1:{s:1:"a";i:1;}}', ['max_depth' => 1]);
foreach (['', 'i:1', 'i:1;x', 'i:99999999999999999999;', 's:5:"ab";', 's:2:"ab"', 's:2:"ab"x', 'd:1.5e3;', 'd:NAN;', 'd:-INF;', 'b:2;', 'r:1;', 'R:1;', 'a:1:{i:0;R:1;}', 'a:2:{i:0;i:1;i:1;R:2;}', 'a:2:{i:0;i:1;i:1;r:2;}', 'a:1:{', 'a:1:{}', 'a:-1:{}', 'a:1:{N;i:1;}', 'a:1:{a:0:{}i:1;}', 'a:2:{i:0;O:8:"stdClass":0:{}i:1;r:2;}', 'S:2:"\61b";', 'x:1;', '}', 'O:8:"stdClass":1:{O:8:"stdClass":0:{}N;}', 'a:9:{i:0;i:1;}'] as $text) {
    show($text);
}
show(serialize([$one = new stdClass, $one, &$one]));

echo $text = serialize([new Old([1, 'b']), new Old('none'), $same = new Old('s'), $same]), "\n";
show($text);
show('O:3:"Old":0:{}');
show('C:3:"Old":9:{i:1;}');
show('C:3:"Old":3:{i:1;}');
show('C:3:"Old":x');
show('C:5:"Point":1:{x}');
show('C:4:"None":1:{x}');
try {
    serialize(new Bad);
} catch (Exception $error) {
    echo $error->getMessage(), "\n";
}

echo str_replace("\0", '~', $text = serialize(new Sleepy)), "\n";
show($text);
foreach ([['a', 'a'], ['a', 'none'], ['typed'], 'x', [1], ['c', 'b']] as Sleepy::$names) {
    echo str_replace("\0", '~', serialize([new Sleepy, 1])), "\n";
}

echo $text = serialize([new Modern(['a' => 1, 5 => new Modern]), Suit::Hearts]), "\n";
show($text);
foreach (['E:11:"Suit:Hearts";', 'E:9:"Suit:None";', 'E:9:"Suit:Wild";', 'E:4:"Suit";', 'E:7:"Point:x";', 'E:6:"None:x";', 'E:11:"Suit:Hearts"', 'O:4:"Suit":0:{}'] as $text) {
    show($text);
}

show('a:2:{i:0;O:6:"Leaves":0:{}i:1;O:6:"Leaves":0:{}}');
foreach ([fn () => 1, new class {}, (function () { yield 1; })()] as $value) {
    try {
        serialize($value);
    } catch (Exception $error) {
        echo $error->getMessage(), "\n";
    }
}
show('O:7:"Closure":0:{}');

$lost = unserialize('O:4:"None":1:{s:1:"a";i:1;}');
echo get_class($lost), ' ', serialize($lost), "\n";
var_dump($lost->a, isset($lost->a), is_object($lost), $lost instanceof __PHP_Incomplete_Class);
foreach ([fn () => $lost->a = 2, function () use ($lost) { unset($lost->a); }, fn () => $lost->go()] as $do) {
    try {
        $do();
    } catch (Error $error) {
        echo $error->getMessage(), "\n";
    }
}

ini_set('unserialize_callback_func', 'load');
function load(string $name): void
{
    echo "wants {$name}\n";
    if ($name === 'Late') {
        eval('class Late { public $here = 1; }');
    }
}
print_r(unserialize('a:2:{i:0;O:4:"Late":0:{}i:1;O:5:"Never":0:{}}'));

$deep = [1];
$deep['self'] = &$deep;
echo serialize($deep), "\n";
$object = new stdClass;
$object->self = $object;
$object->list = [&$object->self, $object];
echo serialize($object), "\n";
