<?php

declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;

class UsersTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->hasMany('Orders');
        $this->addBehavior('Timestamp', ['events' => ['Model.beforeSave' => ['created_at' => 'new']]]);
    }

    public function validationDefault(Validator $validator): Validator
    {
        return $validator->requirePresence(['name', 'email', 'password'], 'create')->notEmptyString('name', 'Your name, please')->maxLength('name', 60)->email('email')->minLength('password', 8);
    }

    public function buildRules(RulesChecker $rules): RulesChecker
    {
        return $rules->add($rules->isUnique(['email'], 'There is one already'), ['errorField' => 'email']);
    }
}
