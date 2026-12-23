<?php
declare(strict_types=1);

namespace App\Model\Table;

use ArrayObject;
use Cake\Event\EventInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use TlaPhp\Php\Model;

class NotesTable extends Table
{
    public function beforeFind(EventInterface $event, SelectQuery $query, ArrayObject $options, bool $primary): void
    {
        Model::record('events', 'beforeFind');
        $query->where(['Notes.text !=' => 'hidden']);
    }
}
