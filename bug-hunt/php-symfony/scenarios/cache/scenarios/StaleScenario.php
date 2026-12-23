<?php
namespace Scen;

use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
use TlaPhp\Php\Model;

/** A read-through cache (CacheInterface::get with a callback) next to an update that deletes the key. */
#[Scenario]
final class StaleScenario
{
    public function setUp(): void
    {
        Model::table('settings', ['name' => 'string', 'value' => 'int'], [['name']], null);
        Model::insert('settings', ['name' => 'limit', 'value' => 1]);
    }

    #[Process]
    public function reader(CacheInterface $cache, Connection $db): void
    {
        $cache->get('limit', function (ItemInterface $item) use ($db) {
            $item->expiresAfter(3600);

            return (int) $db->fetchOne('SELECT value FROM settings WHERE name = ?', ['limit']);
        });
    }

    #[Process]
    public function writer(CacheInterface $cache, Connection $db): void
    {
        $db->executeStatement('UPDATE settings SET value = 2 WHERE name = ?', ['limit']);
        $cache->delete('limit');
    }

    // Real: nothing orders the reader's callback against the writer's delete(); the old value then stays for an hour.
    #[AtEnd]
    public function cacheHoldsNoOldValue(CacheItemPoolInterface $pool): bool
    {
        $item = $pool->getItem('limit');

        return !$item->isHit() || $item->get() === 2;
    }
}
