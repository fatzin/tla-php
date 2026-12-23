<?php

declare(strict_types=1);

use App\Action\RedeemAction;
use App\Action\RedeemAtomicallyAction;
use App\Middleware\RequireCustomer;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

return function (App $app): void {
    $app->group('/coupons', function (RouteCollectorProxy $group) {
        $group->post('/{code}/redeem', RedeemAction::class)->setName('redeem');
        $group->post('/{code}/redeem-atomically', RedeemAtomicallyAction::class);
    })->add(RequireCustomer::class);
};
