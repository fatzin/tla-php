<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;

class CustomersTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('customers');
        $this->setDisplayField('email');
        $this->setPrimaryKey('id');
        $this->hasMany('Orders', ['foreignKey' => 'customer_id', 'dependent' => true]);
    }

    public function validationDefault(Validator $validator): Validator
    {
        return $validator->email('email')->requirePresence('email', 'create')->notEmptyString('email');
    }

    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add($rules->isUnique(['email']), ['errorField' => 'email']);

        return $rules;
    }
}
