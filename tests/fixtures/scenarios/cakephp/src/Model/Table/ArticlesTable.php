<?php
declare(strict_types=1);

namespace App\Model\Table;

use ArrayObject;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;
use TlaPhp\Php\Model;

/** Every event of the table writes its name (and what is typed in its arguments) to the list `events`. */
class ArticlesTable extends Table
{
    public function initialize(array $config): void
    {
        $this->addBehavior('Timestamp');
        $this->belongsTo('Authors');
        $this->hasMany('Comments', ['dependent' => true]);
    }

    public function validationDefault(Validator $validator): Validator
    {
        return $validator
            ->requirePresence('title', 'create')
            ->notEmptyString('title')
            ->maxLength('title', 20)
            ->integer('views');
    }

    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add(fn ($entity) => $entity->title !== 'spam', 'notSpam', ['errorField' => 'title', 'message' => 'No spam']);
        $rules->addCreate(fn ($entity) => $entity->title !== 'nocreate', 'noCreate', ['errorField' => 'title', 'message' => 'Not on create']);
        $rules->addUpdate(fn ($entity) => $entity->title !== 'noupdate', 'noUpdate', ['errorField' => 'title', 'message' => 'Not on update']);
        $rules->addDelete(fn ($entity) => $entity->title !== 'nodelete', 'noDelete', ['errorField' => 'title', 'message' => 'Not on delete']);

        return $rules;
    }

    /** CakePHP passes the operation as fourth argument; arguments that do not come are recorded as `none`. */
    public function beforeRules(EventInterface $event, EntityInterface $entity, ArrayObject $options, ?string $operation = null): void
    {
        Model::record('events', 'beforeRules:' . ($operation ?? 'none'));
    }

    public function afterRules(EventInterface $event, EntityInterface $entity, ArrayObject $options, ?bool $result = null, ?string $operation = null): void
    {
        Model::record('events', 'afterRules:' . ($result === null ? 'none' : ($result ? 'pass' : 'fail')) . ':' . ($operation ?? 'none'));
    }

    public function beforeSave(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        Model::record('events', 'beforeSave:' . ($entity->isNew() ? 'new' : 'old') . ':' . implode(',', $entity->getDirty()));
        if ($entity->title === 'stop-null') {
            $event->stopPropagation();
        }
        if ($entity->title === 'stop-false') {
            $event->stopPropagation();
            $event->setResult(false);
        }
        if ($entity->title === 'stop-entity') {
            $event->stopPropagation();
            $event->setResult($entity);
        }
        if ($entity->title === 'fix-title') {
            $entity->title = 'fixed';
        }
        if ($entity->title === 'boom') {
            throw new \RuntimeException('boom in beforeSave');
        }
    }

    public function afterSave(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        Model::record('events', 'afterSave:' . ($entity->isNew() ? 'new' : 'old') . ':' . implode(',', $entity->getDirty()) . ':' . ($this->getConnection()->inTransaction() ? 'in' : 'out'));
        if ($entity->title === 'boom-after') {
            throw new \RuntimeException('boom in afterSave');
        }
    }

    public function afterSaveCommit(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        Model::record('events', 'afterSaveCommit:' . ($this->getConnection()->inTransaction() ? 'in' : 'out'));
    }

    public function beforeDelete(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        Model::record('events', 'beforeDelete');
        if ($entity->title === 'stop-delete') {
            $event->stopPropagation();
            $event->setResult(true);
        }
    }

    public function afterDelete(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        Model::record('events', 'afterDelete');
    }

    public function afterDeleteCommit(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        Model::record('events', 'afterDeleteCommit');
    }
}
