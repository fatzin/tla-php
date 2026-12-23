<?php
/** The findings about Symfony, on the real framework: see README.md. php symfony.php [part of an id] */
require __DIR__ . '/common.inc.php';
$loader = require (getenv('SYMFONY_APP') ?: __DIR__ . '/symfony') . '/vendor/autoload.php';
if ($source = getenv('SYMFONY_SOURCE')) {
    foreach (array_keys($loader->getPrefixesPsr4()) as $prefix) {
        if (preg_match('/^Symfony\\\\(Component|Bridge|Bundle|Contracts)\\\\/', $prefix) && is_dir($dir = "{$source}/src/" . strtr(rtrim($prefix, '\\'), '\\', '/'))) {
            $loader->setPsr4($prefix, $dir);
        }
    }
}

use Doctrine\DBAL\DriverManager; use Predis\Client; use Psr\Container\ContainerInterface;
use Symfony\Component\Cache\Adapter\RedisTagAwareAdapter; use Symfony\Component\Lock\Key; use Symfony\Component\Lock\LockFactory; use Symfony\Component\Lock\Store\InMemoryStore; use Symfony\Component\Lock\Store\RedisStore;
use Symfony\Component\Messenger\BatchDispatcher; use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection; use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport; use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBus; use Symfony\Component\Messenger\Middleware\DeduplicateMiddleware; use Symfony\Component\Messenger\Middleware\SendMessageMiddleware; use Symfony\Component\Messenger\Stamp\DeduplicateStamp; use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport; use Symfony\Component\Messenger\Transport\Sender\OutboxSender; use Symfony\Component\Messenger\Transport\Sender\SendersLocator; use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Semaphore\PersistingStoreInterface; use Symfony\Component\Semaphore\SemaphoreFactory; use Symfony\Component\Semaphore\Key as SemaphoreKey; use Symfony\Component\Semaphore\Store\RedisStore as SemaphoreRedisStore;

$redis = new Client(['host' => getenv('REDIS_HOST') ?: '127.0.0.1']);
class Order { public function __construct(public string $id) {} }
class Refused {}
class Services implements ContainerInterface { public function __construct(private array $all) {} public function get(string $id): mixed { return $this->all[$id]; } public function has(string $id): bool { return isset($this->all[$id]); } }
class RefuseMiddleware implements Symfony\Component\Messenger\Middleware\MiddlewareInterface { public function handle(Envelope $e, Symfony\Component\Messenger\Middleware\StackInterface $s): Envelope { if ($e->getMessage() instanceof Refused) { throw new DomainException('refused'); } return $s->next()->handle($e, $s); } }
function bus($sender): MessageBus
{
    return new MessageBus([new DeduplicateMiddleware(new LockFactory(new InMemoryStore)), new RefuseMiddleware, new SendMessageMiddleware(new SendersLocator([Order::class => ['orders']], new Services(['orders' => $sender])))]);
}
/** Another process may run between the two steps of deleteItem(). */
class StepTagAdapter extends RedisTagAwareAdapter { protected function doDeleteTagRelations(array $tagData): bool { pause(); return parent::doDeleteTagRelations($tagData); } }
/** The answer of the store takes a while to arrive. */
class SlowStore implements PersistingStoreInterface
{
    public function __construct(private PersistingStoreInterface $store, private int $microseconds) {}
    public function save(SemaphoreKey $key, float $ttlInSecond): void { $this->store->save($key, $ttlInSecond); usleep($this->microseconds); }
    public function delete(SemaphoreKey $key): void { $this->store->delete($key); }
    public function exists(SemaphoreKey $key): bool { return $this->store->exists($key); }
    public function putOffExpiration(SemaphoreKey $key, float $ttlInSecond): void { $this->store->putOffExpiration($key, $ttlInSecond); }
}

finding('S1', 'DeduplicateStamp with BatchDispatcher: a message that was never sent keeps its lock', function () {
    foreach ([true, false] as $dedup) {
        $bus = bus($transport = new InMemoryTransport); $stamps = fn () => $dedup ? [new DeduplicateStamp('order-1')] : [];
        try { (new BatchDispatcher($bus))->run(function ($b) use ($stamps) { $b->dispatch(new Order('1'), $stamps()); $b->dispatch(new Refused); }); $thrown = null; } catch (Throwable $e) { $thrown = $e::class; }
        $after = count($transport->getSent()); $bus->dispatch(new Order('1'), $stamps());
        yield ($dedup ? 'with the stamp' : 'control: without it') . ': exception, sent after the batch, sent after dispatching again [0, 1]' => [$thrown, $after, count($transport->getSent())];
    }
});
finding('S2', 'DeduplicateStamp with the outbox', function () {
    foreach ([true, false] as $rollback) {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $outbox = new DoctrineTransport(new Connection([], $db), new PhpSerializer); $outbox->setup();
        $bus = bus(new OutboxSender($target = new InMemoryTransport, $outbox, 'orders', 'outbox'));
        $stored = fn () => (int) $db->fetchOne('SELECT COUNT(*) FROM messenger_messages');
        $db->beginTransaction(); $bus->dispatch(new Order('1'), [new DeduplicateStamp('order-1')]);
        if ($rollback) {
            $db->rollBack(); $bus->dispatch(new Order('1'), [new DeduplicateStamp('order-1')]);
            yield 'the transaction rolls back; stored after dispatching again [1 expected]' => $stored();
            continue;
        }
        $db->commit(); $bus->dispatch(new Order('1'), [new DeduplicateStamp('order-1')]);
        yield 'control: committed; stored after dispatching again [1, the second is a duplicate]' => $stored();
        foreach ($outbox->get() as $envelope) { $bus->dispatch($envelope->with(new ReceivedStamp('outbox'))); $outbox->ack($envelope); }
        yield 'relayed: waiting in the target queue' => count($target->getSent());
        $bus->dispatch(new Order('1'), [new DeduplicateStamp('order-1')]);
        yield 'dispatched again while it waits there: stored in the outbox [0 expected]' => $stored();
    }
});
finding('S3', 'deleteItem() at the same time as save(): invalidateTags() misses the item', function () use ($redis) {
    foreach ([true, false] as $race) {
        $redis->flushdb(); $pool = fn () => new StepTagAdapter($redis);
        $save = function (string $value) use ($pool) { $p = $pool(); $item = $p->getItem('k')->set($value); $item->tag('t'); return $p->save($item); };
        $save('old');
        interleave(['P' => fn () => $pool()->deleteItem('k'), 'Q' => fn () => $save('new')], $race ? ['P', 'Q', 'P'] : ['P', 'P', 'Q']);
        $pool()->invalidateTags(['t']);
        yield ($race ? 'save() between the two steps of deleteItem()' : 'control: save() after deleteItem()') . ': still a hit after invalidateTags() [false]' => $pool()->getItem('k')->isHit();
    }
});
finding('S4', 'A failed promotion changes the lifetime that a held lock reports', function () use ($redis) {
    foreach ([true, false] as $promote) {
        $redis->flushdb(); $factory = new LockFactory(new RedisStore($redis, 300.0));
        [$p, $q, $w] = [$factory->createLock('r', 1.0, false), $factory->createLock('r', 1.0, false), $factory->createLock('r', 1.0, false)];
        $p->acquireRead(); $q->acquireRead();
        $got = $promote ? $p->acquire() : null;
        usleep(1_200_000);
        yield ($promote ? 'after a failed promotion' : 'control: without it') . ': promoted, W has the lock, P says expired [true], remaining' => [$got, $w->acquire(), $p->isExpired(), round($p->getRemainingLifetime() ?? INF, 0)];
    }
});
finding('S5', 'Semaphore: the lifetime starts after the store answered; exists() ignores the expiry', function () use ($redis) {
    foreach ([400_000, 0] as $delay) {
        $redis->flushdb(); $store = new SemaphoreRedisStore($redis);
        $p = (new SemaphoreFactory(new SlowStore($store, $delay)))->createSemaphore('r', 1, 1, 1.0, false); $q = (new SemaphoreFactory($store))->createSemaphore('r', 1, 1, 1.0, false);
        $t = microtime(true); $p->acquire(); usleep((int) max(0, 1_150_000 - 1e6 * (microtime(true) - $t)));
        yield ($delay ? 'answer 0.4 s late' : 'control: no delay') . ', limit 1: P says it holds it, isAcquired() after the expiry [false]' => [!$p->isExpired(), $p->isAcquired()];
        yield '  Q gets it; both say they hold it [false]' => [$q->acquire(), !$p->isExpired() && !$q->isExpired()];
    }
});
finding('S6', 'Stopwatch::stopSection() without an open section', function () {
    try { (new Symfony\Component\Stopwatch\Stopwatch)->stopSection('x'); yield 'nothing thrown' => ''; } catch (LogicException $e) { yield 'message' => $e->getMessage(); }
});
echo "\nSymfony ", (new ReflectionClass(DeduplicateMiddleware::class))->getFileName(), ' ', Composer\InstalledVersions::getPrettyVersion('symfony/messenger'), ', PHP ', PHP_VERSION, "\n";
