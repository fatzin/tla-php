<?php
namespace Scen;

use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
use TlaPhp\Php\Model;

/** CacheInterface::get(): "$save = false" in the callback means: return the value but do not cache it. */
#[Scenario]
final class SaveFalseScenario
{
    #[Process]
    public function fetch(CacheInterface $cache): void
    {
        for ($i = 0; $i < 2; $i++) {
            $cache->get('rates', function (ItemInterface $item, bool &$save) {
                Model::record('computed', 1);
                $save = false;   // the remote service failed: do not keep the fallback
                return 'fallback';
            });
        }
    }

    // Real: ContractsTrait::doGet() saves only `if ($save)`; nothing is cached, so both calls compute.
    #[AtEnd]
    public function nothingWasCached(): bool
    {
        return count(Model::recorded('computed')) === 2;
    }
}
