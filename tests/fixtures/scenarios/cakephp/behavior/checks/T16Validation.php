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

/** Validation of the input in newEntity() / patchEntity(): errors come from the Validator of the table. */
#[Scenario]
class T16Validation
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
        $articles = $this->fetchTable('Articles');
        $e = $customers->newEntity(['email' => 'not-an-email']);
        $this->same(['email'], array_keys($e->getErrors()), 'an invalid address is an error of newEntity');
        $this->same(['email'], array_keys($e->getError('email')), 'by the name of the rule');
        $this->same(true, $e->hasErrors(), 'hasErrors');
        $this->same(false, $customers->save($e), 'save() refuses it');
        $this->same(0, $customers->find()->count(), 'nothing written');
        $e = $customers->newEntity([]);
        $this->same(['email' => ['_required' => 'This field is required']], $e->getErrors(), 'requirePresence');
        $e = $customers->newEntity(['email' => '']);
        $this->same(['email' => ['_empty' => 'This field cannot be left empty']], $e->getErrors(), 'notEmptyString');
        $e = $customers->newEntity(['email' => 'ok@example.com']);
        $this->same([[], false], [$e->getErrors(), $e->hasErrors()], 'valid input');
        $e = $customers->newEntity(['email' => 'bad'], ['validate' => false]);
        $this->same([], $e->getErrors(), 'validate => false');
        $this->same(true, $customers->save($e) === $e, 'and it is saved');
        // table with maxLength/integer
        $e = $articles->newEntity(['title' => str_repeat('x', 30), 'views' => 'many']);
        $this->same(['title', 'views'], array_keys($e->getErrors()), 'two fields with errors');
        $this->same(['maxLength'], array_keys($e->getError('title')), 'rule maxLength');
        $this->same(['integer'], array_keys($e->getError('views')), 'rule integer');
        // patch of an existing entity: requirePresence create does not apply
        $ok = $articles->saveOrFail($articles->newEntity(['title' => 'fine']));
        $articles->patchEntity($ok, ['views' => 'x']);
        $this->same(['views'], array_keys($ok->getErrors()), 'patch validates what it gets');
        $patched = $articles->patchEntity($articles->get($ok->id), ['body' => 'text']);
        $this->same([[], ['body']], [$patched->getErrors(), $patched->getDirty()], 'no title needed on update');
        // a Validator on its own
        $validator = new \Cake\Validation\Validator();
        $validator->requirePresence('a')->notEmptyString('b')->email('c');
        $this->same(['a' => ['_required' => 'This field is required']], $validator->validate(['b' => 'x']), 'Validator::validate');
        $this->same([], $validator->validate(['a' => 1, 'b' => 'x', 'c' => 'me@example.com']), 'valid');
        $this->same(['c' => ['email' => 'The provided value must be an e-mail address']], $validator->validate(['a' => 1, 'b' => 'x', 'c' => 'nope']), 'email');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
