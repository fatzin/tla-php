<?php

namespace Once;

class NotFound extends \RuntimeException
{
    protected $message = 'not found';
    protected $code = 404;
}

class Shop
{
    public ?Shop $next = null;
    public int $asked = 0;
    private array $prices = ['tea' => 3, 'free' => null];

    public function find(string $name): array
    {
        $this->asked++;
        return $name === 'all' ? $this->prices : [];
    }

    public function open(): self
    {
        $this->asked++;
        return $this;
    }
}

enum Size: string
{
    case Small = 's m';
}

class Filter implements \Countable
{
    public array $sizes = [Size::Small];
    public ?Filter $inner = null;
    protected string $secret = 'x';
    public function count(): int { return 3; }
}

trait Logs
{
    public function log(): string { return implode(' ', [__METHOD__, __CLASS__, __FUNCTION__, __TRAIT__]); }
}

class Job
{
    use Logs { log as write; }
}

abstract class Model
{
    public static function describe(): string { return static::label() . ' ' . static::class; }
    private static function label(): string { return 'model'; }
    private function __clone() {}
    public function copy(): static { return clone $this; }
}

class Order extends Model
{
    protected static function label(): string { return 'order'; }
}

class Bag
{
    private array $data = ['tea' => 3, 'free' => null];

    public function __isset(string $name): bool { echo "isset {$name}, "; return isset($this->data[$name]) || isset($this->$name); }
    public function __get(string $name): mixed { echo "get {$name}, "; return $this->data[$name]; }
}

class OnlyGet
{
    public function __get(string $name): mixed { return ['k' => $name]; }
}

function counter(): \Closure
{
    $count = 0;
    return function () use (&$count) { return ++$count; };
}

function main(): void
{
    // What isset(), empty() and ?? look into is made once.
    $shop = new Shop();
    var_dump(isset($shop->find('all')['tea']), isset($shop->find('all')['free']), empty($shop->find('none')['tea']), isset($shop->open()->next->asked), $shop->find('all')['tea'] ?? 0, $shop->asked);

    // Inside of __isset() the same property is only what the object has.
    $bag = new Bag();
    var_dump(isset($bag->tea), isset($bag->free), empty($bag->tea), $bag->tea ?? 1, $bag->none ?? 1);
    $only = new OnlyGet();
    var_dump(isset($only->x), empty($only->x), isset($only->x['k']), $only->x ?? 1);
    var_dump(number_format(PHP_INT_MAX), \DateTime::createFromFormat('D H:i', 'Wed 10:30')->format('D H:i'));

    // Functions that look into objects see what their caller sees.
    $filter = new Filter();
    $filter->inner = new Filter();
    echo http_build_query($filter), ' ', http_build_query(['filter' => $filter, 'page' => 2]), ' ', sizeof($filter), "\n";
    var_dump(array_column([$bag, new Bag()], 'tea'), array_column([$filter], 'secret'), is_callable('print'));

    // In a trait, __METHOD__ names the trait and __CLASS__ the class.
    echo (new Job())->log(), "\n", (new Job())->write(), "\n";

    // A variable that only the closure still refers to.
    $next = counter();
    echo $next(), $next(), $next(), "\n";

    // Without a message, an exception has the one of its class.
    foreach ([new NotFound(), new NotFound('no tea'), new NotFound('', 7), new \Exception(5)] as $exception) {
        var_dump($exception->getMessage(), $exception->getCode());
    }

    // Numbers as keys do not say which argument it is.
    echo call_user_func_array(fn ($a, $b, $c = 'c') => "$a$b$c", [3 => 'x', 1 => 'y']), "\n";

    // static:: finds the method of the child, and a private __clone() is only for the class.
    echo Order::describe(), "\n", get_class((new Order())->copy()), "\n";
    try {
        clone new Order();
    } catch (\Error $error) {
        echo get_class($error), "\n";
    }

    echo \DateTimeImmutable::createFromFormat('U', '1615687199')->format('c'), "\n";

    $queue = new \SplPriorityQueue();
    foreach (['low' => 1, 'high' => 9, 'middle' => 5] as $name => $priority) {
        $queue->insert($name, $priority);
    }
    $heap = new \SplMinHeap();
    array_map($heap->insert(...), [5, 1, 3]);
    echo $queue->extract(), $queue->extract(), count($queue), ' ', implode(',', iterator_to_array($heap, false)), "\n";
    foreach (new \LimitIterator(new \ArrayIterator(['a' => 1, 'b' => 2, 'c' => 3]), 1, 2) as $key => $value) {
        echo $key, $value;
    }
    echo "\n";
}
