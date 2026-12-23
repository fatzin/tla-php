<?php

namespace Scenarios;

use App\Libraries\Registrar;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** Two people redeem the same code: each must get an answer, one welcome and one taken. */
#[Scenario]
class RegisterScenario
{
    #[Process(times: 2)]
    public function register(Registrar $registrar): void
    {
        Model::record('answers', $registrar->register('XMAS', 'ana@example.com'));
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
class RegisterCheckedScenario extends RegisterScenario
{
    #[Process(times: 2)]
    public function register(Registrar $registrar): void
    {
        Model::record('answers', $registrar->registerChecked('XMAS', 'ana@example.com'));
    }
}
