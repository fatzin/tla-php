<?php

declare(strict_types=1);

namespace Shop;

use Laminas\Db\Adapter\AdapterInterface;
use Laminas\Db\ResultSet\ResultSet;
use Laminas\Db\Sql\Expression;
use Laminas\Db\TableGateway\TableGateway;

class UsersTable extends TableGateway
{
    public function __construct(AdapterInterface $adapter)
    {
        $rows = new ResultSet();
        $rows->setArrayObjectPrototype(new User());
        parent::__construct('users', $adapter, null, $rows);
    }

    public function findBy(string $column, int|string $value): ?User
    {
        return $this->select([$column => $value])->current() ?: null;
    }

    public function add(array $data): User
    {
        $this->insert(['name' => $data['name'], 'email' => $data['email'], 'password' => password_hash($data['password'], PASSWORD_BCRYPT, ['cost' => 4]), 'created_at' => new Expression('NOW()')]);
        return $this->findBy('id', $this->getLastInsertValue());
    }
}
