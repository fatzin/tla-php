<?php

declare(strict_types=1);

namespace App\Action;

use App\Repository\CouponRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class RedeemAtomicallyAction
{
    public function __construct(private readonly CouponRepository $coupons)
    {
    }

    public function __invoke(Request $request, Response $response, array $args): Response
    {
        if (!$this->coupons->takeOne($args['code'])) {
            return $response->withStatus(409);
        }
        $this->coupons->redeem($args['code'], $request->getAttribute('customer'));

        return $response->withStatus(201);
    }
}
