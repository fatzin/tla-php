<?php

declare(strict_types=1);

namespace App\Model\Table;

use App\Model\Entity\Order;
use Cake\Cache\Cache;
use Cake\Event\EventInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;

class OrdersTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->belongsTo('Users', ['joinType' => 'INNER']);
        $this->hasMany('OrderLines', ['propertyName' => 'lines']);
        $this->addBehavior('Timestamp', ['events' => ['Model.beforeSave' => ['created_at' => 'new', 'updated_at' => 'always']]]);
        $this->addBehavior('SoftDelete');
    }

    public function implementedEvents(): array
    {
        return parent::implementedEvents() + ['Model.afterSoftDelete' => 'putBack'];
    }

    public function validationDefault(Validator $validator): Validator
    {
        return $validator->naturalNumber('user_id')->requirePresence(['user_id', 'lines'], 'create')->inList('state', ['open', 'paid', 'sent']);
    }

    public function buildRules(RulesChecker $rules): RulesChecker
    {
        return $rules->add($rules->existsIn('user_id', 'Users'));
    }

    public function findWithLines(SelectQuery $query): SelectQuery
    {
        return $query->contain(['OrderLines' => fn (SelectQuery $lines) => $lines->select(['OrderLines.order_id', 'OrderLines.amount', 'Products.name'])->contain('Products')->orderBy('OrderLines.id')]);
    }

    public function findInState(SelectQuery $query, string $state): SelectQuery
    {
        return $query->where([$this->aliasField('state') => $state]);
    }

    /** All lines or nothing: each one is a transaction inside of the one of the order. */
    public function place(Order $order): bool
    {
        return (bool) $this->getConnection()->transactional(function ($connection) use ($order): bool {
            $total = 0;
            foreach ($order->lines as $index => $line) {
                $isTaken = $connection->transactional(function () use ($line): bool {
                    $products = $this->OrderLines->Products;
                    $line->price = $products->get($line->product_id)->price;
                    return $products->updateAll([$products->newExprForStock($line->amount)], ['id' => $line->product_id, 'stock >=' => $line->amount]) === 1;
                });
                if (!$isTaken) {
                    $order->setError("lines.{$index}", "Product {$line->product_id} is sold out");
                    return false;
                }
                $total += $line->price * $line->amount;
            }
            $order->total = $total;
            return (bool) $this->save($order, ['atomic' => false]);
        });
    }

    public function putBack(EventInterface $event, Order $entity): void
    {
        foreach ($entity->lines ?? $this->OrderLines->findByOrderId($entity->id)->all() as $line) {
            $this->OrderLines->Products->updateAll([$this->OrderLines->Products->newExprForStock(-$line->amount)], ['id' => $line->product_id]);
        }
        Cache::delete('report');
    }
}
