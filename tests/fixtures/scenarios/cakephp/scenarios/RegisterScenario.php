<?php

namespace Scenarios;

use App\Service\OrderService;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** Two people register the same address: each must get an answer. */
#[Scenario]
class RegisterScenario
{
    #[Process(times: 2)]
    public function register(OrderService $orders): void
    {
        Model::record('answers', $orders->register('ana@example.com'));
    }

    #[AtEnd]
    public function everyoneIsAnswered(): bool
    {
        $answers = Model::recorded('answers');
        sort($answers);

        return $answers === ['taken', 'welcome'];
    }
}

#[Scenario]
class RegisterSafelyScenario extends RegisterScenario
{
    #[Process(times: 2)]
    public function register(OrderService $orders): void
    {
        Model::record('answers', $orders->registerSafely('ana@example.com'));
    }
}
