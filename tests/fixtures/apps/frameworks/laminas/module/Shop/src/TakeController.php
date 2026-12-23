<?php

declare(strict_types=1);

namespace Shop;

use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Sql;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\JsonModel;

class TakeController extends AbstractActionController
{
    public function __construct(private readonly Adapter $db)
    {
    }

    public function takeAction()
    {
        $sql = new Sql($this->db);
        $id = (int) $this->params('id');
        $product = $sql->prepareStatementForSqlObject($sql->select('products')->where(['id' => $id]))->execute()->current();
        if (!$product || $product['stock'] < 1) {
            $this->getResponse()->setStatusCode($product ? 409 : 404);
            return new JsonModel(['error' => $product ? 'Sold out' : 'No such product']);
        }
        $sql->prepareStatementForSqlObject($sql->update('products')->set(['stock' => $product['stock'] - 1])->where(['id' => $id]))->execute();
        $sql->prepareStatementForSqlObject($sql->insert('sales')->values(['product_id' => $id, 'sold_at' => new Expression('NOW()')]))->execute();
        return new JsonModel(['left' => $product['stock'] - 1]);
    }

    public function takeSafelyAction()
    {
        $id = (int) $this->params('id');
        $connection = $this->db->getDriver()->getConnection();
        $connection->beginTransaction();
        $product = $this->db->query('SELECT * FROM products WHERE id = ? FOR UPDATE', [$id])->current();
        if (!$product || $product['stock'] < 1) {
            $connection->rollback();
            $this->getResponse()->setStatusCode($product ? 409 : 404);
            return new JsonModel(['error' => $product ? 'Sold out' : 'No such product']);
        }
        $this->db->query('UPDATE products SET stock = stock - 1 WHERE id = ?', [$id]);
        $this->db->query('INSERT INTO sales (product_id) VALUES (?)', [$id]);
        $connection->commit();
        return new JsonModel(['left' => $product['stock'] - 1]);
    }
}
