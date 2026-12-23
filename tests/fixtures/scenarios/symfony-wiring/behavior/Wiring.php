<?php

declare(strict_types=1);

namespace Behavior;

use App\Service\Checkout;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** Services built as config/services.yaml and their attributes say. */
#[Scenario]
class Wiring
{
    #[Process]
    public function describe(Checkout $checkout): void
    {
        Model::record('checkout', $checkout->describe());
    }

    #[AtEnd]
    public function builtAsConfigured(): bool
    {
        return Model::recorded('checkout') === [['https://pay.example/v1 3 BRL', 'system', 'paid in BRL!', 'free', 3, 1]];
    }
}
