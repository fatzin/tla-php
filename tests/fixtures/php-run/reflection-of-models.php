<?php

/** What a framework asks of its models when it starts, and which the interpreter answers without a stand-in. */
#[Attribute]
final class ScopeOf
{
    public function __construct(public string $name = 'none')
    {
    }
}
#[Attribute(Attribute::TARGET_ALL | Attribute::IS_REPEATABLE)]
class Marks
{
}
final class MoreMarks extends Marks
{
}
trait Dates
{
    public static function bootDates(): string
    {
        return 'dates';
    }

    #[ScopeOf('late')]
    protected function late(): void
    {
    }
}
trait Slugs
{
    use Dates;

    private function hidden(): void
    {
    }
}
#[Marks]
#[MoreMarks]
abstract class Base
{
    use Slugs;

    private function own(): void
    {
    }

    abstract public function table(): string;
}
#[ScopeOf]
class Post extends Base
{
    public function __construct(public int $id = 0)
    {
    }

    public function table(): string
    {
        return 'posts';
    }

    #[Marks, ScopeOf('open')]
    public static function open(): void
    {
    }
}

/** @param array<ReflectionAttribute<object>> $attributes */
function names(array $attributes): string
{
    return implode(',', array_map(static fn (ReflectionAttribute $one) => $one->getName() . ($one->isRepeated() ? '*' : ''), $attributes));
}

function main(): void
{
    foreach ([Post::class, '\\Post', 'post', new Post(3), Base::class, Slugs::class, ScopeOf::class] as $of) {
        $class = new ReflectionClass($of);
        echo $class->getName(), ' ', $class->name, ' ', $class->getParentClass() === false ? 'no parent' : $class->getParentClass()->getName(), "\n";
        echo '  traits ', json_encode(array_map(static fn (ReflectionClass $trait) => $trait->name, $class->getTraits())), "\n";
        echo '  attributes [', names($class->getAttributes()), '] [', names($class->getAttributes(ScopeOf::class)), '] [', names($class->getAttributes('\\scopeof')), '] [', names($class->getAttributes(Marks::class)), '] [',
            names($class->getAttributes(Marks::class, ReflectionAttribute::IS_INSTANCEOF)), '] [', names($class->getAttributes(name: Marks::class)), '] [', names($class->getAttributes('NotThere')), "]\n";
        foreach ($class->getMethods() as $method) {
            echo '  ', $method->class, '::', $method->getName(), $method->isStatic() ? ' static' : '', ' [', names($method->getAttributes()), '] [', names($method->getAttributes(ScopeOf::class)), '] [',
                names($method->getAttributes(Marks::class, ReflectionAttribute::IS_INSTANCEOF)), "]\n";
        }
        echo '  static: ', count($class->getMethods(ReflectionMethod::IS_STATIC)), implode(',', array_map(static fn (ReflectionMethod $method) => $method->getName(), $class->getMethods(ReflectionMethod::IS_STATIC))), "\n";
    }
    echo (new ReflectionMethod('Post', 'OPEN'))->getAttributes(ScopeOf::class)[0]->newInstance()->name, "\n";
    foreach ([static fn () => new ReflectionClass('Gone'), static fn () => (new ReflectionClass('Post'))->getAttributes('Gone', 2), static fn () => (new ReflectionClass('Post'))->getAttributes(null, 8),
        static fn () => (new ReflectionMethod('Post', 'open'))->getAttributes('Gone', 2)] as $wrong) {
        try {
            $wrong();
        } catch (Throwable $error) {
            echo $error::class, ': ', $error->getMessage(), "\n";
        }
    }
    $count = function () { static $n = 10; return ++$n; };
    $count();
    $copy = clone $count;
    $fresh = clone $copy;
    echo $count(), ' ', $count(), ' ', $copy(), ' ', $fresh(), ' ', $fresh(), ' ', $copy(), "\n";
}
