<?php
declare(strict_types=1);

namespace App\Service;

use Cake\Http\Exception\ConflictException;
use Cake\ORM\Locator\LocatorAwareTrait;

class OrderService
{
    use LocatorAwareTrait;

    /** save() writes the stock that PHP computed from the one it read. */
    public function place(int $customerId, int $productId, int $quantity): int
    {
        $products = $this->fetchTable('Products');
        $product = $products->get($productId);
        if ($product->stock < $quantity) {
            throw new ConflictException('Out of stock');
        }
        $product->stock -= $quantity;
        $products->saveOrFail($product);

        return $this->create($customerId, $productId, $quantity);
    }

    /** The same with the row locked from the read to the commit. */
    public function placeLocked(int $customerId, int $productId, int $quantity): int
    {
        $products = $this->fetchTable('Products');

        return $products->getConnection()->transactional(function () use ($products, $customerId, $productId, $quantity) {
            $product = $products->find()->where(['id' => $productId])->epilog('FOR UPDATE')->firstOrFail();
            if ($product->stock < $quantity) {
                throw new ConflictException('Out of stock');
            }
            $product->stock -= $quantity;
            $products->saveOrFail($product);

            return $this->create($customerId, $productId, $quantity);
        });
    }

    private function create(int $customerId, int $productId, int $quantity): int
    {
        $orders = $this->fetchTable('Orders');
        $order = $orders->newEntity(['customer_id' => $customerId, 'order_items' => [['product_id' => $productId, 'quantity' => $quantity]]]);

        return $orders->saveOrFail($order)->id;
    }

    /** The rule isUnique is a query before the insert: two requests can both pass it. */
    public function register(string $email): string
    {
        $customers = $this->fetchTable('Customers');
        $customer = $customers->newEntity(['email' => $email]);

        return $customers->save($customer) ? 'welcome' : 'taken';
    }

    /** CakePHP wraps the PDOException: its getCode() is an int (23000), and its errorInfo is on getPrevious(). */
    public function registerSafely(string $email): string
    {
        try {
            return $this->register($email);
        } catch (\PDOException $error) {
            if ($error->getCode() === 23000) {
                return 'taken';
            }
            throw $error;
        }
    }
}
