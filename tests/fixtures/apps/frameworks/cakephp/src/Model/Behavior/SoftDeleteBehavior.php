<?php

declare(strict_types=1);

namespace App\Model\Behavior;

use ArrayObject;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use Cake\I18n\DateTime;
use Cake\ORM\Behavior;
use Cake\ORM\Query\SelectQuery;

/** A row that is deleted stays, with the time. */
class SoftDeleteBehavior extends Behavior
{
    protected array $_defaultConfig = ['field' => 'deleted_at'];

    public function beforeFind(EventInterface $event, SelectQuery $query, ArrayObject $options, bool $primary): void
    {
        if (($options['withDeleted'] ?? false) === false) {
            $query->where([$this->_table->aliasField($this->getConfig('field')) . ' IS' => null]);
        }
    }

    public function beforeDelete(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        $this->_table->updateAll([$this->getConfig('field') => DateTime::now()], ['id' => $entity->id]);
        $this->_table->dispatchEvent('Model.afterSoftDelete', compact('entity', 'options'));
        $event->stopPropagation();
        $event->setResult(true);
    }
}
