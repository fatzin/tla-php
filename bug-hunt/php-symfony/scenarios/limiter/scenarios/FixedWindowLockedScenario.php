<?php
namespace Scen;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;
use Symfony\Component\Lock\LockFactory;
use TlaPhp\Php\Attribute\{Invariant, Process, Scenario};
use TlaPhp\Php\Model;

/** The same with a LockFactory. */
#[Scenario]
final class FixedWindowLockedScenario
{
    #[Process(times: 2)]
    public function hit(CacheItemPoolInterface $pool, LockFactory $locks): void
    {
        $factory = new RateLimiterFactory(['id' => 'api', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 hour'], new CacheStorage($pool), $locks);
        if ($factory->create('user-1')->consume()->isAccepted()) {
            Model::record('accepted', 1);
        }
    }

    // limit: 1 per hour, and no time passes
    #[Invariant]
    public function atMostOneAccepted(): bool
    {
        return count(Model::recorded('accepted')) <= 1;
    }
}
