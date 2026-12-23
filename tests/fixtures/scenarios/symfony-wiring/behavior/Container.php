<?php

declare(strict_types=1);

namespace Behavior;

use App\Legacy\LegacyEvent;
use App\Legacy\LegacyMessage;
use App\Legacy\Seen;
use App\Service\Named;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** What services.yaml registers: tags, `exclude`, `autoconfigure: false`, named aliases and #[Target]. */
#[Scenario]
class Container
{
    #[Process]
    public function run(MessageBusInterface $bus, EventDispatcherInterface $events, Named $named): void
    {
        $bus->dispatch(new LegacyMessage());
        $events->dispatch(new LegacyEvent());
        $events->dispatch(new Seen());
        Model::record('named', $named->describe());
    }

    #[AtEnd]
    public function asTheRealContainerBuildsIt(): bool
    {
        return Model::recorded('heard') === ['legacy handler', 'legacy listener']
            && Model::recorded('seen') === ['included']
            && Model::recorded('named') === [['https://pay.example/v1 3 BRL', 'free', 'free']];
    }
}
