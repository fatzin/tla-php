<?php
declare(strict_types=1);

namespace App\Model\Table;

use ArrayObject;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use Cake\ORM\Table;

/** The events as the documentation of CakePHP declares them, with all their arguments required. */
class StrictNotesTable extends Table
{
    public function initialize(array $config): void
    {
        $this->setTable('notes');
    }

    public function beforeRules(EventInterface $event, EntityInterface $entity, ArrayObject $options, string $operation): void
    {
        \TlaPhp\Php\Model::record('events', "strict beforeRules:{$operation}");
    }

    public function afterRules(EventInterface $event, EntityInterface $entity, ArrayObject $options, bool $result, string $operation): void
    {
        \TlaPhp\Php\Model::record('events', 'strict afterRules:' . ($result ? 'pass' : 'fail') . ":{$operation}");
    }
}
