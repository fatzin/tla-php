<?php

declare(strict_types=1);

namespace Scenarios;

use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** Two customers redeem a coupon that has one use left, through the routes of the application. */
#[Scenario]
class RedeemScenario
{
    protected string $action = 'redeem';

    public function setUp(): void
    {
        Model::table('coupons', ['code' => 'string', 'uses_left' => 'int'], [['code']]);
        Model::table('redemptions', ['code' => 'string', 'customer_id' => 'int']);
        Model::insert('coupons', ['code' => 'WELCOME', 'uses_left' => 1]);
    }

    private function redeem(int $customer): void
    {
        /** @var App $app */
        $app = require __DIR__ . '/../app/app.php';
        $request = (new ServerRequestFactory())->createServerRequest('POST', "/coupons/WELCOME/{$this->action}");
        Model::record('answers', $app->handle($request->withHeader('X-Customer', (string) $customer))->getStatusCode());
    }

    #[Process]
    public function ana(): void
    {
        $this->redeem(1);
    }

    #[Process]
    public function bob(): void
    {
        $this->redeem(2);
    }

    #[Invariant]
    public function theCouponIsUsedOnce(): bool
    {
        return count(Model::rows('redemptions')) <= 1;
    }
}

#[Scenario]
class RedeemAtomicallyScenario extends RedeemScenario
{
    protected string $action = 'redeem-atomically';
}
