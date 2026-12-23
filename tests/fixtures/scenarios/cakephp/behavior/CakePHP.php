<?php

namespace Behavior;

use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\Database\Exception\NestedTransactionRollbackException;
use Cake\Database\Expression\QueryExpression;
use Cake\Datasource\ConnectionManager;
use Cake\Datasource\Exception\RecordNotFoundException;
use Cake\I18n\DateTime;
use Cake\ORM\Exception\PersistenceFailedException;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\ORM\Query\SelectQuery;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** What CakePHP documents, statement by statement. */
#[Scenario]
class CakePHP
{
    use LocatorAwareTrait;

    private function same(mixed $expected, mixed $actual, string $what): void
    {
        if ($expected !== $actual) {
            throw new \Error("{$what}: " . var_export($expected, true) . ' expected, got ' . var_export($actual, true));
        }
    }

    private function throws(string $class, \Closure $do, string $what): \Throwable
    {
        try {
            $do();
        } catch (\Throwable $error) {
            $this->same(true, $error instanceof $class, $what . ' (' . $error::class . ': ' . $error->getMessage() . ')');

            return $error;
        }
        throw new \Error("{$what}: nothing was thrown");
    }

    public function boot(): void
    {
        Configure::write('Shop.currency', 'EUR');
    }

    #[Process]
    public function run(): void
    {
        $customers = $this->fetchTable('Customers');
        $products = $this->fetchTable('Products');
        $orders = $this->fetchTable('Orders');
        $db = ConnectionManager::get('default');

        // Entities
        $ana = $customers->newEntity(['email' => 'ANA@example.com', 'credit' => 100]);
        $this->same([true, true, null], [$ana->isNew(), $ana->isDirty('email'), $ana->credit], 'mass assignment');
        $customers->saveOrFail($ana);
        $this->same([1, false, false, 'ana@example.com', 'example.com'], [$ana->id, $ana->isNew(), $ana->isDirty(), $ana->email, $ana->domain], 'saved');
        $this->same([true, 0], [$customers->get(1)->active, $customers->get(1)->credit], 'types and defaults');
        $same = $customers->newEntity(['email' => 'ana@example.com']);
        $this->same(false, $customers->save($same), 'isUnique');
        $this->same(['_isUnique' => 'This value is already in use'], $same->getError('email'), 'error of the rule: keyed by the name of the rule');
        $this->throws(PersistenceFailedException::class, fn () => $customers->saveOrFail($customers->newEntity(['email' => 'ana@example.com'])), 'saveOrFail');
        $this->throws(RecordNotFoundException::class, fn () => $customers->get(9), 'get');
        $this->throws(\InvalidArgumentException::class, fn () => $customers->find()->where(['email' => null]), 'null needs IS');

        // Associations
        $products->saveManyOrFail($products->newEntities([['name' => 'Lamp', 'stock' => '5', 'price' => '9.5'], ['name' => 'Desk', 'stock' => 0]]));
        $lamp = $products->find()->where(['name' => 'Lamp'])->first();
        $this->same([5, '9.50'], [$lamp->stock, $lamp->price], 'integer and decimal');
        $sofa = $products->saveOrFail($products->newEntity(['name' => 'Sofa', 'tags' => [['name' => 'soft'], ['name' => 'big']]]));
        $this->same(['soft', 'big'], array_map(fn ($tag) => $tag->name, $products->get($sofa->id, contain: ['Tags'])->tags), 'belongsToMany');
        $products->deleteOrFail($sofa);
        $this->same(0, (int) $db->execute('SELECT COUNT(*) FROM products_tags')->fetchColumn(0), 'its links go with it');
        $this->same(false, $orders->save($orders->newEntity(['customer_id' => 77])), 'existsIn');
        $this->same(false, $orders->save($orders->newEntity(['customer_id' => 1, 'status' => 'forbidden'])), 'beforeSave can stop it');
        $order = $orders->saveOrFail($orders->newEntity(['customer_id' => 1, 'order_items' => [['product_id' => 1, 'quantity' => 2], ['product_id' => 2, 'quantity' => 1]]]));
        $this->same('2026-01-01 00:00:00', $order->created->toDateTimeString(), 'Timestamp');
        $read = $orders->get(1, contain: ['Customers', 'OrderItems.Products']);
        $this->same('ana@example.com', $read->customer->email, 'belongsTo');
        $this->same(['Lamp', 'Desk'], array_map(fn ($item) => $item->product->name, $read->order_items), 'nested contain');
        $big = $orders->find()->contain('OrderItems', fn (SelectQuery $query) => $query->where(['OrderItems.quantity >' => 1]))->first();
        $this->same([2], array_map(fn ($item) => $item->quantity, $big->order_items), 'contain with conditions');
        $this->same(1, $orders->find()->matching('OrderItems.Products', fn ($query) => $query->where(['Products.name' => 'Lamp']))->count(), 'matching');
        $this->same(0, $orders->find()->innerJoinWith('Customers', fn ($query) => $query->where(['Customers.email' => 'x']))->count(), 'innerJoinWith');

        // Finders and conditions
        $this->same(['Lamp'], $products->find('available')->all()->extract('name')->toList(), 'custom finder');
        $this->same(0, $products->find('available', atLeast: 6)->count(), 'finder with arguments');
        $this->same([1 => 'ana@example.com'], $customers->find('list')->toArray(), 'list');
        $this->same(2, $products->find()->where(['OR' => [['stock' => 0], ['stock >' => 4]]])->count(), 'or');
        $this->same(1, $products->find()->where(fn (QueryExpression $exp) => $exp->gte('stock', 1)->isNotNull('name'))->count(), 'expressions');
        $this->same(1, $products->find()->where(['NOT' => ['name' => 'Lamp'], 'id IN' => [1, 2]])->count(), 'not and in');
        $this->same('Desk', $products->findByStock(0)->first()->name, 'dynamic finder');
        $this->same([['name' => 'Desk'], ['name' => 'Lamp']], $products->find()->select(['name'])->orderBy(['name' => 'ASC'])->disableHydration()->toArray(), 'arrays');
        $query = $products->find();
        $this->same(5, (int) $query->select(['total' => $query->func()->sum('stock')])->first()->total, 'functions');

        // Only what changed is written, and updateAll() is one statement
        $lamp = $products->get(1);
        $products->updateAll(['stock' => 3], ['id' => 1]);
        $lamp->name = 'Lantern';
        $products->saveOrFail($lamp);
        $this->same(3, $products->get(1)->stock, 'the stock was not dirty');
        $this->same(1, $products->updateAll(new QueryExpression('stock = stock - 1'), ['id' => 1, 'stock >=' => 1]), 'expression');
        $this->same(0, $products->updateAll(['stock = stock - 5'], ['id' => 1, 'stock >=' => 5]), 'no row');
        $this->same(2, $products->get(1)->stock, 'after both');
        $this->same('Chair', $products->findOrCreate(['name' => 'Chair'])->name, 'findOrCreate');
        $this->same(3, $products->findOrCreate(['name' => 'Chair'])->id - 1, 'found');

        // Transactions
        $this->same(false, $db->transactional(function () use ($products) {
            $products->updateAll(['stock' => 0], ['id' => 1]);

            return false;
        }), 'false rolls back');
        $this->same(2, $products->get(1)->stock, 'rolled back');
        $this->throws(NestedTransactionRollbackException::class, fn () => $db->transactional(function () use ($db, $customers) {
            // The error of the inner one is hidden, and the outer one cannot commit.
            $customers->save($customers->newEntity(['email' => 'ana@example.com']));

            return true;
        }), 'a nested rollback');
        $this->same(false, $db->inTransaction(), 'nothing is left open');
        $error = $this->throws(\PDOException::class, fn () => $db->insert('customers', ['email' => 'ana@example.com']), 'unique key');
        $this->same(23000, $error->getCode(), 'code: an int, the PDOException is its previous one');
        $this->same(['email' => 'ana@example.com'], $db->execute('SELECT email FROM customers WHERE id = ?', [1])->fetch('assoc'), 'execute');

        // Deleting
        $this->same(true, $customers->delete($customers->get(1)), 'delete');
        $this->same([0, 0], [$orders->find()->count(), $customers->find()->count()], 'dependent');

        // Others
        $calls = 0;
        $compute = function () use (&$calls) { return ++$calls; };
        $this->same([1, 1], [Cache::remember('n', $compute), Cache::remember('n', $compute)], 'cache');
        $this->same('EUR', Configure::read('Shop.currency'), 'configuration');
        $this->same('2026-01-01 01:00:00', DateTime::now()->addHours(1)->toDateTimeString(), 'time');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
