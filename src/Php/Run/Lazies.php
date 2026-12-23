<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\Node\Stmt\Class_;

/**
 * The lazy objects of PHP 8.4 for a program on the command line. A ghost fills itself in. A proxy has an object made
 * that answers for it from then on, and stays a different one.
 */
final class Lazies
{
    private const int SKIP_INITIALIZATION_ON_SERIALIZE = 8;
    private const int SKIP_DESTRUCTOR = 16;

    /** @var \WeakMap<Obj, true> those that are being filled in */
    private \WeakMap $busy;

    public function __construct(private readonly Interpreter $interpreter)
    {
        $this->busy = new \WeakMap();
    }

    private function reflectionError(string $message): Thrown
    {
        return $this->interpreter->error('ReflectionException', $message);
    }

    /**
     * What a method of ReflectionClass does.
     *
     * @param list<mixed> $args
     */
    public function call(string $what, ClassDef $class, array $args): mixed
    {
        switch ($what) {
            case 'newLazyGhost':
            case 'newLazyProxy':
                [$initializer, $options] = $args;
                $this->checkOptions("ReflectionClass::{$what}(): Argument #2 (\$options)", $options, false);
                $this->needOwn($class);
                if ($class->isAbstract()) {
                    return $this->interpreter->instantiate($class, []);
                }
                $object = $this->interpreter->make($class, []);
                $this->begin($object, $what === 'newLazyGhost' ? 'ghost' : 'proxy', $initializer, $options);
                return $object;
            case 'resetAsLazyGhost':
            case 'resetAsLazyProxy':
                [$object, $initializer, $options] = $args;
                $this->checkObject($what, $class, $object);
                $this->checkOptions("ReflectionClass::{$what}(): Argument #3 (\$options)", $options, true);
                $this->reset($object, $class, $what === 'resetAsLazyGhost' ? 'ghost' : 'proxy', $initializer, $options);
                return null;
            case 'initializeLazyObject':
                $this->checkObject($what, $class, $args[0]);
                return $this->interpreter->realize($args[0]);
            case 'markLazyObjectAsInitialized':
                $this->checkObject($what, $class, $args[0]);
                if ($args[0]->lazy !== null) {
                    $args[0]->props += array_diff_key($this->interpreter->getDefaults($this->interpreter->classOf($args[0])), $args[0]->settled);
                    $this->end($args[0]);
                }
                return $args[0];
            case 'getLazyInitializer':
                $this->checkObject($what, $class, $args[0]);
                return $args[0]->lazy === null ? null : $args[0]->initializer;
        }
        throw new \LogicException($what);
    }

    private function checkObject(string $method, ClassDef $class, Obj $object): void
    {
        if (!$this->interpreter->classOf($object)->isA($class->name)) {
            throw $this->interpreter->error('TypeError', "ReflectionClass::{$method}(): Argument #1 (\$object) must be of type {$class->name}, {$object->class} given");
        }
    }

    private function checkOptions(string $where, int $options, bool $resets): void
    {
        if (($options & ~(self::SKIP_INITIALIZATION_ON_SERIALIZE | self::SKIP_DESTRUCTOR)) !== 0) {
            throw $this->reflectionError("{$where} contains invalid flags");
        }
        if (!$resets && ($options & self::SKIP_DESTRUCTOR) !== 0) {
            throw $this->reflectionError("{$where} does not accept ReflectionClass::SKIP_DESTRUCTOR");
        }
    }

    private function needOwn(ClassDef $class): void
    {
        for ($one = $class; $one !== null; $one = $one->parent) {
            if (($one->isStub || Program::isOfPhp($one->name)) && $one->name !== 'stdClass') {
                throw $this->interpreter->error('Error', "Cannot make instance of internal class lazy: {$class->name} " . ($one === $class ? 'is internal' : "inherits internal class {$one->name}"));
            }
        }
    }

    private function begin(Obj $object, string $kind, mixed $initializer, int $options): void
    {
        [$object->lazy, $object->laziness, $object->initializer] = [$this->interpreter->toLambda($initializer), $kind, $initializer];
        $object->staysLazy = ($options & self::SKIP_INITIALIZATION_ON_SERIALIZE) !== 0;
        $this->interpreter->settle($object);
        if ($object->lazy === null) {
            $object->initializer = null;
        }
    }

    private function end(Obj $object): void
    {
        [$object->lazy, $object->laziness, $object->initializer, $object->settled, $object->staysLazy] = [null, null, null, [], false];
    }

    private function reset(Obj $object, ClassDef $class, string $kind, mixed $initializer, int $options): void
    {
        if ($object->lazy !== null) {
            throw $this->reflectionError('Object is already lazy');
        }
        $this->needOwn($class);
        for ($one = $object; $one !== null; $one = $one->instance) {
            if ($one->rounds > 0) {
                throw $this->interpreter->error('Error', 'Can not reset an object during property iteration');
            }
        }
        if ($object->instance !== null) {
            $object->instance = null;
            $this->interpreter->destroy();
        } elseif (isset($this->busy[$object])) {
            throw $this->interpreter->error('Error', 'Can not reset an object while it is being initialized');
        } elseif (($options & self::SKIP_DESTRUCTOR) === 0 && $object instanceof MortalObj && !$object->isDestroyed) {
            $object->isDestroyed = true;
            $thrown = $this->interpreter->end($object, null);
            if ($thrown !== null) {
                throw $thrown;
            }
        }
        if ($object instanceof MortalObj) {
            $object->isDestroyed = false;
        }
        $of = $this->interpreter->classOf($object);
        $slots = $of->slots;
        $kept = $settled = [];
        $isFinal = $of->node instanceof Class_ && $of->node->isFinal();
        foreach ($slots as $key => $def) {
            // What only a child has is not lazy when the object was made so as one of its parent.
            $isKept = ($class !== $of && !isset($class->slots[$key])) || ($def->isReadonly && array_key_exists($key, $object->props) && ($isFinal || self::isFinal($def)));
            if ($isKept) {
                $settled[$key] = true;
                if (array_key_exists($key, $object->props)) {
                    $kept[$key] = &$object->props[$key];
                }
            }
        }
        [$gone, $object->props, $object->settled, $object->gone] = [$object->props, $kept, $settled, []];
        $this->begin($object, $kind, $initializer, $options);
        unset($gone, $kept);
    }

    private static function isFinal(PropertyDef $def): bool
    {
        foreach ($def->class->node->getProperties() as $statement) {
            foreach ($statement->props as $one) {
                if ($one->name->toString() === $def->name) {
                    return $statement->isFinal();
                }
            }
        }
        return false;
    }

    /** Fills in an object, or has the one made that a proxy stands for. */
    public function initialize(Obj $object): void
    {
        [$lazy, $laziness, $initializer, $props, $settled, $gone, $stays] = [$object->lazy, $object->laziness, $object->initializer, $object->props, $object->settled, $object->gone, $object->staysLazy];
        if ($lazy === null) {
            return;
        }
        $defaults = $this->interpreter->getDefaults($this->interpreter->classOf($object));
        $isGhost = $laziness === 'ghost';
        [$object->lazy, $object->laziness, $object->settled] = [null, null, []];
        if ($isGhost) {
            $object->props += array_diff_key($defaults, $settled);
        }
        $this->busy[$object] = true;
        try {
            $made = $this->interpreter->callLambda($lazy, [$object], true);
            if ($isGhost) {
                if ($made !== null) {
                    throw $this->interpreter->error('TypeError', 'Lazy object initializer must return NULL or no value');
                }
            } else {
                $this->checkMade($object, $made);
                [$object->instance, $object->props, $object->gone] = [$made, [], []];
            }
            [$object->initializer, $object->staysLazy] = [null, false];
        } catch (\Throwable $error) {
            // It is as if nobody had asked: the next one who does tries again.
            [$object->lazy, $object->laziness, $object->initializer, $object->settled, $object->staysLazy] = [$lazy, $laziness, $initializer, $settled, $stays];
            if ($isGhost) {
                [$object->props, $object->gone] = [$props, $gone];
            } else {
                // What it wrote to the proxy itself stays there.
                $object->settled += array_map(static fn (mixed $value) => true, $object->props);
            }
            throw $error;
        } finally {
            unset($this->busy[$object]);
        }
    }

    private function checkMade(Obj $proxy, mixed $made): void
    {
        $class = $this->interpreter->classOf($proxy);
        if (!$made instanceof Obj) {
            throw $this->interpreter->error('TypeError', "Lazy proxy factory must return an instance of a class compatible with {$class->name}, " . Types::nameOf($made) . ' returned');
        }
        $of = $this->interpreter->classOf($made);
        if ($of !== $class && (!$class->isA($of->name) || count($class->properties) !== count($of->properties) || $class->getMethod('__destruct') !== $of->getMethod('__destruct') || $class->getMethod('__clone') !== $of->getMethod('__clone'))) {
            throw $this->interpreter->error('TypeError', "The real instance class {$of->name} is not compatible with the proxy class {$class->name}. The proxy must be a instance of the same class as the real instance, or a sub-class with no additional properties, and no overrides of the __destructor or __clone methods.");
        }
        if ($made === $proxy || $made->lazy !== null || $made->instance !== null) {
            throw $this->interpreter->error('Error', 'Lazy proxy factory must return a non-lazy object');
        }
    }
}
