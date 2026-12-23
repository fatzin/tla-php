<?php

declare(strict_types=1);

namespace App\Shop;

use PDO;
use PDOException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;

final class Products
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function list(Request $request, Response $response): Response
    {
        return $this->say($response, $this->db->query('SELECT id, name, price, stock FROM products ORDER BY name')->fetchAll());
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        return $this->say($response, $this->find($request, (int) $args['id']));
    }

    public function add(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        if (trim((string) ($data['name'] ?? '')) === '') {
            return $this->say($response, ['errors' => ['name' => 'A product needs a name']], 422);
        }
        try {
            $this->db->prepare('INSERT INTO products (name, price, stock) VALUES (:name, :price, :stock)')->execute(['name' => $data['name'], 'price' => $data['price'] ?? 0, 'stock' => (int) ($data['stock'] ?? 0)]);
        } catch (PDOException $error) {
            return $this->say($response, ['errors' => ['name' => $error->errorInfo[1] === 1062 ? 'There is one already' : 'It was not saved']], 409);
        }
        return $this->say($response, $this->find($request, (int) $this->db->lastInsertId()), 201);
    }

    public function take(Request $request, Response $response, array $args): Response
    {
        $product = $this->find($request, (int) $args['id']);
        if ($product['stock'] < 1) {
            return $this->say($response, ['error' => 'Sold out'], 409);
        }
        $this->db->prepare('UPDATE products SET stock = ? WHERE id = ?')->execute([$product['stock'] - 1, $product['id']]);
        $this->db->prepare('INSERT INTO sales (product_id, sold_at) VALUES (?, NOW())')->execute([$product['id']]);
        return $this->say($response, ['left' => $product['stock'] - 1]);
    }

    public function takeSafely(Request $request, Response $response, array $args): Response
    {
        $this->db->beginTransaction();
        $product = $this->find($request, (int) $args['id'], ' FOR UPDATE');
        if ($product['stock'] < 1) {
            $this->db->rollBack();
            return $this->say($response, ['error' => 'Sold out'], 409);
        }
        $this->db->prepare('UPDATE products SET stock = stock - 1 WHERE id = ?')->execute([$product['id']]);
        $this->db->prepare('INSERT INTO sales (product_id, sold_at) VALUES (?, NOW())')->execute([$product['id']]);
        $this->db->commit();
        return $this->say($response, ['left' => $product['stock'] - 1]);
    }

    private function find(Request $request, int $id, string $lock = ''): array
    {
        $statement = $this->db->prepare("SELECT id, name, price, stock FROM products WHERE id = ?{$lock}");
        $statement->execute([$id]);
        return $statement->fetch() ?: throw new HttpNotFoundException($request, 'No such product');
    }

    private function say(Response $response, array $data, int $status = 200): Response
    {
        $response->getBody()->write(json_encode($data, JSON_THROW_ON_ERROR));
        return $response->withStatus($status)->withHeader('Content-Type', 'application/json');
    }
}
