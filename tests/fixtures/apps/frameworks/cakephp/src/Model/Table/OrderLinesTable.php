<?php

declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;

class OrderLinesTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->belongsTo('Orders');
        $this->belongsTo('Products', ['joinType' => 'INNER']);
    }

    public function validationDefault(Validator $validator): Validator
    {
        return $validator->requirePresence(['product_id', 'amount'])->naturalNumber('product_id')->naturalNumber('amount');
    }

    public function buildRules(RulesChecker $rules): RulesChecker
    {
        return $rules->add($rules->existsIn('product_id', 'Products', 'There is no such product'));
    }
}
