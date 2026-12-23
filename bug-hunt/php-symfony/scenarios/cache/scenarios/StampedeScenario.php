<?php
namespace Scen;

use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
use TlaPhp\Php\Model;

/** Two web requests ask for the same missing key: Symfony Cache "get()" has stampede protection (LockRegistry), once per host. */
#[Scenario]
final class StampedeScenario
{
    #[Process(times: 2)]
    public function request(CacheInterface $cache): void
    {
        $cache->get('report', function (ItemInterface $item) {
            $item->expiresAfter(60);
            Model::step('slow query');
            Model::record('computed', 1);
            return 42;
        });
    }

    // Real, in php-fpm: the second request waits on the flock of LockRegistry and finds the value. In the CLI the wrapper is disabled.
    #[AtEnd]
    public function computedOnce(): bool
    {
        return count(Model::recorded('computed')) === 1;
    }
}
