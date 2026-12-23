<?php

declare(strict_types=1);

namespace App\Model\Table;

use Cake\Database\Expression\QueryExpression;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;

class ProductsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->hasMany('Sales');
    }

    public function validationDefault(Validator $validator): Validator
    {
        return $validator->scalar('name')->maxLength('name', 60)->requirePresence('name', 'create')->notEmptyString('name')->decimal('price')->nonNegativeInteger('stock');
    }

    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add($rules->isUnique(['name']));
        return $rules;
    }

    /** The stock without so many: the database counts, and not PHP. */
    public function newExprForStock(int $amount): QueryExpression
    {
        return new QueryExpression('stock = stock - ' . $amount);
    }
}
