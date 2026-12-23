<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;

class ProductsTable extends Table
{
    public function initialize(array $config): void
    {
        $this->belongsToMany('Tags');
    }

    public function findAvailable(SelectQuery $query, int $atLeast = 1): SelectQuery
    {
        return $query->where(['Products.stock >=' => $atLeast]);
    }
}
