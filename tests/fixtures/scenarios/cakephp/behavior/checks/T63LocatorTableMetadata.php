<?php

namespace Behavior\Checks;

use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\Datasource\ConnectionManager;
use Cake\ORM\Locator\LocatorAwareTrait;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** The locator and what a table says about itself. */
#[Scenario]
class T63LocatorTableMetadata
{
    use LocatorAwareTrait;

    // BEGIN HELPERS
    private function show(mixed $value): string
    {
        if (is_object($value)) {
            return 'object ' . $value::class;
        }
        if (is_array($value)) {
            $shown = [];
            foreach ($value as $key => $one) {
                $shown[$key] = is_object($one) ? 'object ' . $one::class : (is_array($one) ? $this->show($one) : $one);
            }

            return var_export($shown, true);
        }

        return var_export($value, true);
    }

    private function same(mixed $expected, mixed $actual, string $what): void
    {
        if ($expected !== $actual) {
            throw new \Error("{$what}: " . $this->show($expected) . ' expected, got ' . $this->show($actual));
        }
    }

    private function throws(string $class, \Closure $do, string $what): \Throwable
    {
        try {
            $do();
        } catch (\Throwable $error) {
            if (!($error instanceof $class)) {
                throw new \Error("{$what}: expected {$class}, got " . $error::class . ': ' . $error->getMessage());
            }

            return $error;
        }
        throw new \Error("{$what}: nothing was thrown");
    }
    // END HELPERS

    #[Process]
    public function run(): void
    {
        $customers = $this->fetchTable('Customers');
        $this->same(true, $customers === $this->fetchTable('Customers'), 'the same instance twice');
        $locator = \Cake\ORM\TableRegistry::getTableLocator();
        $this->same([true, false], [$locator->exists('Customers'), $locator->exists('Other')], 'exists');
        $this->same(['customers', 'Customers', 'id', 'email'], [$customers->getTable(), $customers->getAlias(), $customers->getPrimaryKey(), $customers->getDisplayField()], 'names');
        $this->same(['order_items', 'OrderItems'], [$this->fetchTable('OrderItems')->getTable(), $this->fetchTable('OrderItems')->getAlias()], 'underscored table');
        $this->same(['name', 'title', 'status'], [$this->fetchTable('Products')->getDisplayField(), $this->fetchTable('Articles')->getDisplayField(), $this->fetchTable('Orders')->getDisplayField()], 'display field by convention');
        $this->same([\App\Model\Entity\Customer::class, \Cake\ORM\Entity::class, \App\Model\Entity\Article::class], [$customers->getEntityClass(), $this->fetchTable('Products')->getEntityClass(), $this->fetchTable('Articles')->getEntityClass()], 'entity classes');
        $this->same([true, false], [$customers->hasField('email'), $customers->hasField('nothing')], 'hasField');
        $this->same(true, $this->fetchTable('Orders')->hasAssociation('Customers'), 'hasAssociation');
        $this->same('customer', $this->fetchTable('Orders')->getAssociation('Customers')->getProperty(), 'property of a belongsTo');
        $this->same('order_items', $this->fetchTable('Orders')->getAssociation('OrderItems')->getProperty(), 'property of a hasMany');
        $this->throws(\InvalidArgumentException::class, fn () => $customers->getAssociation('Nothing'), 'unknown association');
        $locator->clear();
        $this->same(false, $locator->exists('Customers'), 'clear');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
