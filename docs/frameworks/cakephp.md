# CakePHP 5

This page is about calling a class of the application, with stand-ins for CakePHP. To send requests to the whole application, with its real `vendor/`, see [Checking a route](../routes.md).

Tables come from `config/Migrations`, table and entity classes from `src/Model`.

<!-- tla: exit 12 -->
```php
<?php

namespace App\Model\Table {

    use Cake\ORM\Table;

    class ProductsTable extends Table
    {
        public function initialize(array $config): void
        {
            $this->hasMany('OrderItems');
        }
    }

    class OrderItemsTable extends Table
    {
        public function initialize(array $config): void
        {
            $this->belongsTo('Products');
        }
    }
}

namespace Scenarios {

    use Cake\ORM\TableRegistry;
    use TlaPhp\Php\Attribute\{Invariant, Process, Scenario};
    use TlaPhp\Php\Model;

    class OrderService
    {
        public function place(int $product, int $quantity): bool
        {
            $products = TableRegistry::getTableLocator()->get('Products');

            return $products->getConnection()->transactional(function () use ($products, $product, $quantity): bool {
                $row = $products->get($product);
                if ($row->stock < $quantity) {
                    return false;
                }
                $row->stock -= $quantity;
                $products->saveOrFail($row);
                $items = $products->OrderItems;
                $items->saveOrFail($items->newEntity(['product_id' => $product, 'quantity' => $quantity]));

                return true;
            });
        }
    }

    #[Scenario]
    class OrderScenario
    {
        public function setUp(): void
        {
            Model::table('products', ['id' => 'integer', 'stock' => 'integer']);
            Model::table('order_items', ['id' => 'integer', 'product_id' => 'integer', 'quantity' => 'integer']);
            Model::insert('products', ['stock' => 1]);
        }

        #[Process(times: 2)]
        public function buy(OrderService $orders): void
        {
            $orders->place(1, 1);
        }

        #[Invariant]
        public function nothingIsSoldTwice(): bool
        {
            return count(Model::rows('order_items')) <= 1;
        }
    }
}
```

The fix is to lock the row as it is read:

<!-- tla: exit 0; replaces OrderService::place -->
```php
public function place(int $product, int $quantity): bool
{
    $products = TableRegistry::getTableLocator()->get('Products');

    return $products->getConnection()->transactional(function () use ($products, $product, $quantity): bool {
        $row = $products->find()->where(['id' => $product])->epilog('FOR UPDATE')->firstOrFail();
        if ($row->stock < $quantity) {
            return false;
        }
        $row->stock -= $quantity;
        $products->saveOrFail($row);
        $items = $products->OrderItems;
        $items->saveOrFail($items->newEntity(['product_id' => $product, 'quantity' => $quantity]));

        return true;
    });
}
```

## What is modelled

Tables, entities, associations, finders, `contain()`, `matching()`, validation, application rules, events, `transactional()` with savepoints, `Timestamp`,
migrations, the cache, `Configure`, `Cake\I18n\DateTime`.

## Good to know

- **`transactional()`** commits unless the function returns false or throws. `false` rolls back without an exception.
- **`save()` returns false** when a rule fails, and nothing happens unless you look. Use `saveOrFail()`.
- **`isUnique()`** is a query before the insert: it needs a unique key as well.
- **`findOrCreate()`** has no lock, either.
- **`save()` updates the fields that changed**, with the values that were computed from the row as it was read. `updateAll()` with an expression does it in the database.

## What is refused

The HTTP client, the queue plugin, `patchEntities()`, `replaceLinks()`, merging data into a hasMany that has rows, behaviors other than Timestamp and your own.

Examples: [tests/fixtures/scenarios/cakephp](../../tests/fixtures/scenarios/cakephp).
