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

/** The fixture's registerSafely(): another request inserts the address between the isUnique rule and the INSERT. */
#[Scenario]
class T06RegisterSafelyRace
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
        // CakePHP wraps the PDOException: its code is the int 23000, so the check `=== 23000` works, and `=== '23000'` would not.
        $service = new \App\Service\OrderService();
        $fired = false;
        \Cake\Event\EventManager::instance()->on('Model.beforeSave', function () use (&$fired) {
            if (!$fired) {
                $fired = true;
                ConnectionManager::get('default')->insert('customers', ['email' => 'race@example.com']);
            }
        });
        $this->same('taken', $service->registerSafely('race@example.com'), 'registerSafely answers taken');
        $this->same(false, ConnectionManager::get('default')->inTransaction(), 'nothing is open');
        $this->same(0, (int) ConnectionManager::get('default')->execute('SELECT COUNT(*) FROM customers')->fetchColumn(0), 'everything, also the row of the other request (same connection), was rolled back');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
