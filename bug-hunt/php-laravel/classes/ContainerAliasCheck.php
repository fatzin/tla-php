<?php

declare(strict_types=1);

namespace Checks;

use Illuminate\Container\Container;
use TlaPhp\Php\Attribute\{Constraint, Ignore, Invariant, Values};

/**
 * The real Illuminate\Container\Container, only its alias bookkeeping: alias(), bind(), instance(), forgetInstance().
 * Documented (docblocks): alias() "Alias a type to a different name"; getAlias() "Get the alias for an abstract if available";
 * dropStaleInstances() "Drop all of the stale instances and aliases".
 * Two arrays describe the same thing: $aliases maps alias => abstract and $abstractAliases maps abstract => aliases,
 * which getContextualConcrete() reads. The check: they always agree.
 */
final class ContainerAliasCheck extends Container
{
    public function alias(#[Values('a', 'b')] $abstract, #[Values('a', 'b')] $alias)
    {
        parent::alias($abstract, $alias);
    }

    #[Ignore('bind() leaves the alias lists stale: see the report; here it is left out to look at the rest')]
    public function bind($abstract, $concrete = null, $shared = false)
    {
        parent::bind($abstract, $concrete, $shared);
    }

    public function instance(#[Values('a', 'b')] $abstract, #[Values(1)] $instance)
    {
        return parent::instance($abstract, $instance);
    }

    public function forgetInstance(#[Values('a', 'b')] $abstract)
    {
        parent::forgetInstance($abstract);
    }

    public function getAlias(#[Values('a', 'b')] $abstract)
    {
        return parent::getAlias($abstract);
    }

    public function isAlias(#[Values('a', 'b')] $name)
    {
        return parent::isAlias($name);
    }

    public function bound(#[Values('a', 'b')] $abstract)
    {
        return parent::bound($abstract);
    }

    public function offsetUnset(#[Values('a', 'b')] $key): void
    {
        parent::offsetUnset($key);
    }

    #[Ignore('not part of the alias model')] public function when(...$args) { return parent::when(...$args); }
    #[Ignore('not part of the alias model')] public function whenHasAttribute(...$args) { return parent::whenHasAttribute(...$args); }
    #[Ignore('not part of the alias model')] public function has(...$args) { return parent::has(...$args); }
    #[Ignore('not part of the alias model')] public function resolved(...$args) { return parent::resolved(...$args); }
    #[Ignore('not part of the alias model')] public function isShared(...$args) { return parent::isShared(...$args); }
    #[Ignore('not part of the alias model')] public function hasMethodBinding(...$args) { return parent::hasMethodBinding(...$args); }
    #[Ignore('not part of the alias model')] public function bindMethod(...$args) { return parent::bindMethod(...$args); }
    #[Ignore('not part of the alias model')] public function callMethodBinding(...$args) { return parent::callMethodBinding(...$args); }
    #[Ignore('not part of the alias model')] public function addContextualBinding(...$args) { return parent::addContextualBinding(...$args); }
    #[Ignore('not part of the alias model')] public function bindIf(...$args) { return parent::bindIf(...$args); }
    #[Ignore('not part of the alias model')] public function singleton(...$args) { return parent::singleton(...$args); }
    #[Ignore('not part of the alias model')] public function singletonIf(...$args) { return parent::singletonIf(...$args); }
    #[Ignore('not part of the alias model')] public function scoped(...$args) { return parent::scoped(...$args); }
    #[Ignore('not part of the alias model')] public function scopedIf(...$args) { return parent::scopedIf(...$args); }
    #[Ignore('not part of the alias model')] public function extend(...$args) { return parent::extend(...$args); }
    #[Ignore('not part of the alias model')] public function tag(...$args) { return parent::tag(...$args); }
    #[Ignore('not part of the alias model')] public function tagged(...$args) { return parent::tagged(...$args); }
    #[Ignore('not part of the alias model')] public function rebinding(...$args) { return parent::rebinding(...$args); }
    #[Ignore('not part of the alias model')] public function refresh(...$args) { return parent::refresh(...$args); }
    #[Ignore('not part of the alias model')] public function wrap(...$args) { return parent::wrap(...$args); }
    #[Ignore('not part of the alias model')] public function call(...$args) { return parent::call(...$args); }
    #[Ignore('not part of the alias model')] public function factory(...$args) { return parent::factory(...$args); }
    #[Ignore('not part of the alias model')] public function makeWith(...$args) { return parent::makeWith(...$args); }
    #[Ignore('not part of the alias model')] public function make(...$args) { return parent::make(...$args); }
    #[Ignore('not part of the alias model')] public function get(...$args) { return parent::get(...$args); }
    #[Ignore('not part of the alias model')] public function build(...$args) { return parent::build(...$args); }
    #[Ignore('not part of the alias model')] public function resolveFromAttribute(...$args) { return parent::resolveFromAttribute(...$args); }
    #[Ignore('not part of the alias model')] public function beforeResolving(...$args) { return parent::beforeResolving(...$args); }
    #[Ignore('not part of the alias model')] public function resolving(...$args) { return parent::resolving(...$args); }
    #[Ignore('not part of the alias model')] public function afterResolving(...$args) { return parent::afterResolving(...$args); }
    #[Ignore('not part of the alias model')] public function afterResolvingAttribute(...$args) { return parent::afterResolvingAttribute(...$args); }
    #[Ignore('not part of the alias model')] public function fireAfterResolvingAttributeCallbacks(...$args) { return parent::fireAfterResolvingAttributeCallbacks(...$args); }
    #[Ignore('not part of the alias model')] public function currentlyResolving(...$args) { return parent::currentlyResolving(...$args); }
    #[Ignore('not part of the alias model')] public function getBindings(...$args) { return parent::getBindings(...$args); }
    #[Ignore('not part of the alias model')] public function forgetExtenders(...$args) { return parent::forgetExtenders(...$args); }
    #[Ignore('not part of the alias model')] public function forgetInstances(...$args) { return parent::forgetInstances(...$args); }
    #[Ignore('not part of the alias model')] public function forgetScopedInstances(...$args) { return parent::forgetScopedInstances(...$args); }
    #[Ignore('not part of the alias model')] public function resolveEnvironmentUsing(...$args) { return parent::resolveEnvironmentUsing(...$args); }
    #[Ignore('not part of the alias model')] public function currentEnvironmentIs(...$args) { return parent::currentEnvironmentIs(...$args); }
    #[Ignore('not part of the alias model')] public function offsetExists(...$args) { return parent::offsetExists(...$args); }
    #[Ignore('not part of the alias model')] public function offsetGet(...$args) { return parent::offsetGet(...$args); }
    #[Ignore('not part of the alias model')] public function offsetSet(...$args) { return parent::offsetSet(...$args); }

    #[Constraint]
    public function small(): bool
    {
        foreach ($this->abstractAliases as $aliases) {
            // alias() appends and removeAbstractAlias() unsets, so the indexes of a list only grow
            if ($aliases !== [] && max(array_keys($aliases)) > 2) {
                return false;
            }
        }
        return true;
    }

    #[Invariant]
    public function everyAliasIsListedUnderItsAbstract(): bool
    {
        foreach ($this->aliases as $alias => $abstract) {
            if (!in_array($alias, $this->abstractAliases[$abstract] ?? [], true)) {
                return false;
            }
        }
        return true;
    }

    #[Invariant]
    public function everyListedAliasIsAnAlias(): bool
    {
        foreach ($this->abstractAliases as $abstract => $aliases) {
            foreach ($aliases as $alias) {
                if (($this->aliases[$alias] ?? null) !== $abstract) {
                    return false;
                }
            }
        }
        return true;
    }
}
