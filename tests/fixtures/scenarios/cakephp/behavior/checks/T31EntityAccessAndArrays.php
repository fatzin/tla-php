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

/** Mass assignment, visibility, toArray(). */
#[Scenario]
class T31EntityAccessAndArrays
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
        $c = $customers->newEntity(['email' => 'A@B.com', 'credit' => 50, 'id' => 9, 'unknown' => 'x']);
        $this->same(['a@b.com', null, null, null], [$c->email, $c->credit, $c->id, $c->unknown], 'only the accessible fields come in');
        $this->same(['email', 'active', 'credit', 'id'], array_keys(['email' => 1, 'active' => 1, 'credit' => 1, 'id' => 1]), 'sanity');
        $this->same([true, true, false, false], [$c->isAccessible('email'), $c->isAccessible('active'), $c->isAccessible('credit'), $c->isAccessible('id')], 'isAccessible');
        $c2 = $customers->newEntity(['email' => 'x@y.com', 'credit' => 7], ['accessibleFields' => ['credit' => true]]);
        $this->same(7, $c2->credit, 'accessibleFields option');
        $c3 = new \App\Model\Entity\Customer(['email' => 'X@Y.com', 'credit' => 7]);
        $this->same(['x@y.com', 7], [$c3->email, $c3->credit], 'the constructor does not guard but runs setters');
        $c3->patch(['credit' => 8, 'email' => 'Z@Y.com']);
        $this->same([7, 'z@y.com'], [$c3->credit, $c3->email], 'patch() guards');
        $this->same(['email' => 'z@y.com', 'credit' => 7, 'domain' => 'y.com'], $c3->toArray(), 'toArray with the virtual field');
        $this->same(['email', 'credit', 'domain'], $c3->getVisible(), 'getVisible');
        $this->same(['email' => 'z@y.com', 'credit' => 7, 'domain' => 'y.com'], json_decode(json_encode($c3), true), 'json');
        $this->same(['z@y.com', 'z@y.com', true], [$c3['email'], $c3->get('email'), isset($c3['email'])], 'array access');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
