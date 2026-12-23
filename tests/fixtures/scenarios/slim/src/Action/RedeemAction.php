<?php

declare(strict_types=1);

namespace App\Action;

use App\Repository\CouponRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;

/** Another request can take the last use between the read and the write. */
final class RedeemAction
{
    public function __construct(private readonly CouponRepository $coupons)
    {
    }

    public function __invoke(Request $request, Response $response, array $args): Response
    {
        $left = $this->coupons->findUsesLeft($args['code']) ?? throw new HttpNotFoundException($request);
        if ($left === 0) {
            return $response->withStatus(409);
        }
        $this->coupons->setUsesLeft($args['code'], $left - 1);
        $this->coupons->redeem($args['code'], $request->getAttribute('customer'));
        $response->getBody()->write((string) json_encode(['left' => $left - 1]));

        return $response->withHeader('Content-Type', 'application/json')->withStatus(201);
    }
}
