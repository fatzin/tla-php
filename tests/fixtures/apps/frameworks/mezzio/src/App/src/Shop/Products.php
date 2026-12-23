<?php

declare(strict_types=1);

namespace App\Shop;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Laminas\Diactoros\Response\JsonResponse;
use Mezzio\Router\RouteResult;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class Products implements RequestHandlerInterface
{
    public function __construct(private readonly Connection $db)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $id = (int) $request->getAttribute('id');
        return match ($request->getAttribute(RouteResult::class)->getMatchedRouteName()) {
            'products.list' => new JsonResponse($this->db->createQueryBuilder()->select('*')->from('products')->orderBy('name')->fetchAllAssociative()),
            'products.show' => $this->show($id),
            'products.add' => $this->add((array) $request->getParsedBody()),
            'products.take' => $this->take($id),
            'products.take-safely' => $this->takeSafely($id),
        };
    }

    private function show(int $id, int $status = 200): ResponseInterface
    {
        $product = $this->db->fetchAssociative('SELECT * FROM products WHERE id = ?', [$id]);
        return $product === false ? new JsonResponse(['error' => 'No such product'], 404) : new JsonResponse($product, $status);
    }

    private function add(array $data): ResponseInterface
    {
        if (($data['name'] ?? '') === '') {
            return new JsonResponse(['errors' => ['name' => 'A product needs a name']], 422);
        }
        try {
            $this->db->insert('products', array_intersect_key($data, ['name' => 1, 'price' => 1, 'stock' => 1]));
        } catch (UniqueConstraintViolationException) {
            return new JsonResponse(['error' => 'There is one already'], 409);
        }
        return $this->show((int) $this->db->lastInsertId(), 201);
    }

    private function take(int $id): ResponseInterface
    {
        $stock = $this->db->fetchOne('SELECT stock FROM products WHERE id = ?', [$id]);
        if ($stock === false || $stock < 1) {
            return new JsonResponse(['error' => $stock === false ? 'No such product' : 'Sold out'], $stock === false ? 404 : 409);
        }
        $this->db->update('products', ['stock' => $stock - 1], ['id' => $id]);
        $this->db->insert('sales', ['product_id' => $id, 'sold_at' => date('Y-m-d H:i:s')]);
        return new JsonResponse(['left' => $stock - 1]);
    }

    private function takeSafely(int $id): ResponseInterface
    {
        return $this->db->transactional(function (Connection $db) use ($id): ResponseInterface {
            if ($db->executeStatement('UPDATE products SET stock = stock - 1 WHERE id = ? AND stock > 0', [$id]) === 0) {
                return new JsonResponse(['error' => 'Sold out'], 409);
            }
            $db->insert('sales', ['product_id' => $id]);
            return new JsonResponse(['left' => $db->fetchOne('SELECT stock FROM products WHERE id = ?', [$id])]);
        });
    }
}
