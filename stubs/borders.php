<?php

// Where a whole application ends. Each class here is the last one of its package before something outside of PHP:
// the store of a lock, the transport of a queue or of mail, the client of HTTP; or a toolbar for developers, which keeps
// each request in a database of its own. All that is in front of it is real,
// so these implement the interfaces of the package itself, and are used for a scenario with TlaPhp\Php\App only.

namespace Symfony\Component\Lock\Store {
/** What Lock does is real. A blocking one waits here as long as it takes, instead of asking again and again. */
abstract class SharedStore_ implements \Symfony\Component\Lock\BlockingStoreInterface
{
    const IS_SHARED = true;
    /** Whether a lock lasts until its process or connection ends, whatever its ttl. */
    protected bool $isOfProcess = false;

    public function __construct(...$arguments) {}
    public function save(\Symfony\Component\Lock\Key $key): void
    {
        if (!$this->take($key, 'lock_get')) {
            throw new \Symfony\Component\Lock\Exception\LockConflictedException();
        }
    }
    public function waitAndSave(\Symfony\Component\Lock\Key $key): void { $this->take($key, 'lock_wait'); }
    private function take(object $key, string $how): bool
    {
        if ($key->hasState(self::class) && $this->exists($key)) {
            return true;
        }
        $token = \TlaPhp\token();
        // The stores that forget begin with 300 seconds, and Lock gives the real ttl right after.
        if (!\TlaPhp\op($how, (string) $key, $token, $this->isOfProcess ? null : 300, $this->isOfProcess)) {
            return false;
        }
        $key->setState(self::class, $token);
        $key->markUnserializable();
        return true;
    }
    public function putOffExpiration(\Symfony\Component\Lock\Key $key, float $ttl): void
    {
        if ($this->isOfProcess) {
            return;
        }
        $key->reduceLifetime($ttl);
        if (!$key->hasState(self::class) || !\TlaPhp\op('lock_refresh', (string) $key, $key->getState(self::class), (int) ceil($ttl))) {
            throw new \Symfony\Component\Lock\Exception\LockConflictedException();
        }
    }
    public function delete(\Symfony\Component\Lock\Key $key): void
    {
        if ($key->hasState(self::class)) {
            \TlaPhp\op('lock_release', (string) $key, $key->getState(self::class), '');
            $key->removeState(self::class);
        }
    }
    public function exists(\Symfony\Component\Lock\Key $key): bool { return $key->hasState(self::class) && \TlaPhp\op('cache_lock_owner', (string) $key) === $key->getState(self::class); }
}
abstract class ProcessStore_ extends SharedStore_ { protected bool $isOfProcess = true; }
class FlockStore extends ProcessStore_ {}
class SemaphoreStore extends ProcessStore_ { public static function isSupported(): bool { return true; } }
class MysqlStore extends ProcessStore_ {}
class PostgreSqlStore extends ProcessStore_ {}
class DoctrineDbalMysqlStore extends ProcessStore_ {}
class DoctrineDbalPostgreSqlStore extends ProcessStore_ {}
class ZookeeperStore extends ProcessStore_ {}
class RedisStore extends SharedStore_ {}
class MemcachedStore extends SharedStore_ { public static function isSupported(): bool { return true; } }
class PdoStore extends SharedStore_ { public function configureSchema(...$arguments): void {} }
class DoctrineDbalStore extends SharedStore_ { public function configureSchema(...$arguments): void {} }
class MongoDbStore extends SharedStore_ {}
}

namespace Symfony\Component\Messenger\Transport {
class TransportFactory implements TransportFactoryInterface
{
    public function __construct(private iterable $factories) {}
    public function createTransport(string $dsn, array $options, Serialization\SerializerInterface $serializer): TransportInterface
    {
        if (preg_match('/^(sync|in-memory):/', $dsn) === 1) {
            foreach ($this->factories as $factory) {
                if ($factory->supports($dsn, $options)) {
                    return $factory->createTransport($dsn, $options, $serializer);
                }
            }
        }
        return new \TlaPhp\Php\App\SymfonyTransport($options['transport_name'] ?? 'async', $dsn, $serializer);
    }
    public function supports(string $dsn, array $options): bool { return true; }
}
}

namespace Symfony\Component\Mailer {
class Transport
{
    public function __construct(private iterable $factories = [], ...$arguments) {}
    public static function fromDsn(string $dsn, ...$arguments): Transport\TransportInterface { return new \TlaPhp\Php\App\SymfonyMail($dsn); }
    public static function fromDsns(array $dsns, ...$arguments): Transport\TransportInterface { return (new self())->fromStrings($dsns); }
    public function fromStrings(array $dsns): Transport\Transports
    {
        $transports = [];
        foreach ($dsns as $name => $dsn) {
            $transports[$name] = $this->fromString($dsn);
        }
        return new Transport\Transports($transports);
    }
    public function fromString(string $dsn, ...$arguments): Transport\TransportInterface
    {
        $dispatcher = null;
        foreach ($this->factories as $factory) {
            $dispatcher ??= $factory instanceof Transport\AbstractTransportFactory ? (fn () => $this->dispatcher)->call($factory) : null;
        }
        return new \TlaPhp\Php\App\SymfonyMail($dsn, $dispatcher);
    }
    public static function getDefaultFactories(...$arguments): \Traversable { return new \ArrayIterator([]); }
}
}

namespace Symfony\Component\HttpClient {
final class HttpClient
{
    public static function create(array $defaultOptions = [], int $maxHostConnections = 6, int $maxPendingPushes = 50): \Symfony\Contracts\HttpClient\HttpClientInterface
    {
        $client = new \TlaPhp\Php\App\SymfonyWeb(\TlaPhp\Php\App\SymfonyWeb::answer(...), null);
        return $defaultOptions === [] ? $client : $client->withOptions($defaultOptions);
    }
    public static function createForBaseUri(string $baseUri, array $defaultOptions = [], int $maxHostConnections = 6, int $maxPendingPushes = 50): \Symfony\Contracts\HttpClient\HttpClientInterface
    {
        return ScopingHttpClient::forBaseUri(self::create([], $maxHostConnections, $maxPendingPushes), $baseUri, $defaultOptions);
    }
}
}

namespace Symfony\Component\HttpFoundation\Session\Storage {
/** A session that all requests with its cookie share. PHP locks the file of one from session_start() until it is written. */
class NativeSessionStorage extends MockArraySessionStorage
{
    const IS_SHARED = true;
    private object $handler_;
    private bool $isLocked_ = false;
    private string $token_ = '';

    public function __construct(array $options = [], mixed $handler = null, ?MetadataBag $metaBag = null)
    {
        parent::__construct($options['name'] ?? 'PHPSESSID', $metaBag);
        $this->handler_ = $handler ?? new \SessionHandler();
    }
    public function getSaveHandler(): object { return $this->handler_; }
    public function setOptions(array $options): void {}
    public function start(): bool
    {
        if ($this->started) {
            return true;
        }
        if ($this->id === '') {
            $this->id = $this->generateId();
        }
        $this->lock_();
        $kept = \TlaPhp\op('cache_get', "session:{$this->id}");
        $this->data = $kept === null ? [] : \TlaPhp\thaw($kept['value']);
        $this->loadSession();
        return true;
    }
    private function lock_(): void
    {
        if ($this->handler_ instanceof \SessionHandler || ($this->handler_ instanceof Handler\StrictSessionHandler)) {
            $this->token_ = \TlaPhp\token();
            \TlaPhp\op('lock_wait', "session:{$this->id}", $this->token_, null, true);
            $this->isLocked_ = true;
        } else {
            \TlaPhp\note('Two requests of one session may run at once here: its handler (' . $this->handler_::class . ') is taken to lock nothing');
        }
    }
    private function unlock_(): void
    {
        if ($this->isLocked_) {
            \TlaPhp\op('lock_release', "session:{$this->id}", $this->token_, '');
            $this->isLocked_ = false;
        }
    }
    public function regenerate(bool $destroy = false, ?int $lifetime = null): bool
    {
        if (!$this->started) {
            return false;
        }
        if ($destroy) {
            \TlaPhp\op('cache_forget', "session:{$this->id}");
        }
        $this->unlock_();
        $this->metadataBag->stampNew($lifetime);
        $this->id = $this->generateId();
        $this->lock_();
        return true;
    }
    public function save(): void
    {
        \TlaPhp\op('cache_put', "session:{$this->id}", ['value' => \TlaPhp\freeze(array_filter($this->data, fn ($part) => $part !== []))], null);
        $this->unlock_();
        $this->started = false;
        $this->closed = true;
    }
}
}

namespace Symfony\Component\Cache\Adapter {
/** The store of the pools that keep which items have a tag: that an item has it is an entry of its own. */
trait SharedTags
{
    use SharedStore { doSave as private saveItems_; doDelete as private deleteItems_; }
    protected function doSave(array $values, int $lifetime, array $addTagData = [], array $removeTagData = []): array
    {
        $this->saveItems_($values, $lifetime);
        foreach ($addTagData as $tag => $ids) {
            foreach ($ids as $id) {
                \TlaPhp\op('cache_put', "{$tag}\0{$id}", true, null);
            }
        }
        $this->doDeleteTagRelations($removeTagData);
        return [];
    }
    protected function doDelete(array $ids, array $tagData = []): bool { return $this->deleteItems_($ids); }
    protected function doDeleteTagRelations(array $tagData): bool
    {
        foreach ($tagData as $tag => $ids) {
            foreach ($ids as $id) {
                \TlaPhp\op('cache_forget', "{$tag}\0{$id}");
            }
        }
        return true;
    }
    protected function doInvalidate(array $tagIds): bool
    {
        foreach ($tagIds as $tag) {
            \TlaPhp\op('cache_untag', $tag);
        }
        return true;
    }
    public function prune(): bool { return true; }
}
class FilesystemTagAwareAdapter extends AbstractTagAwareAdapter implements \Symfony\Component\Cache\PruneableInterface
{
    use SharedTags;
    public function __construct(string $namespace = '', int $defaultLifetime = 0, ?string $directory = null, mixed $marshaller = null) { parent::__construct($namespace, $defaultLifetime); }
}
class RedisTagAwareAdapter extends AbstractTagAwareAdapter implements \Symfony\Component\Cache\PruneableInterface
{
    use SharedTags;
    public function __construct(mixed $redis, string $namespace = '', int $defaultLifetime = 0, mixed $marshaller = null) { parent::__construct($namespace, $defaultLifetime); }
}
class PdoTagAwareAdapter extends AbstractTagAwareAdapter implements \Symfony\Component\Cache\PruneableInterface
{
    use SharedTags;
    public function __construct(mixed $connOrDsn, string $namespace = '', int $defaultLifetime = 0, array $options = [], mixed $marshaller = null) { parent::__construct($namespace, $defaultLifetime); }
}
}

namespace Illuminate\Cache {
/** What the stores of Laravel do that keep their values outside of the process. */
trait SharedStore_
{
    use RetrievesMultipleKeys;
    protected string $prefix_ = '';
    private ?string $locks_ = null;

    private function name_($key): string { return static::KIND . "/{$this->prefix_}{$key}"; }
    /** many() gives a value for a key that is not there too, which these stores do not look at. */
    public function get($key, $ignored = null)
    {
        $value = \TlaPhp\thaw(\TlaPhp\op('cache_get', $this->name_($key), static::KIND === 'file'));
        // Redis keeps numbers as they are written, and does not say that they were numbers.
        return static::KIND === 'redis' && (is_int($value) || is_float($value)) ? (string) $value : $value;
    }
    public function put($key, $value, $seconds) { return \TlaPhp\op('cache_put', $this->name_($key), \TlaPhp\freeze($value), static::KIND === 'file' ? (int) $seconds : max(1, (int) $seconds)); }
    public function add($key, $value, $seconds) { return \TlaPhp\op('cache_add', $this->name_($key), \TlaPhp\freeze($value), max(1, (int) $seconds)); }
    public function increment($key, $value = 1) { return \TlaPhp\op('cache_increment', $this->name_($key), $value, false, static::KIND === 'redis' ? 'refuse' : 'cast'); }
    public function decrement($key, $value = 1) { return $this->increment($key, -$value); }
    public function forever($key, $value) { return \TlaPhp\op('cache_put', $this->name_($key), \TlaPhp\freeze($value), null); }
    public function touch($key, $seconds) { return \TlaPhp\op('cache_expire', $this->name_($key), (int) $seconds); }
    public function forget($key) { return \TlaPhp\op('cache_forget', $this->name_($key)); }
    public function flush() { return \TlaPhp\op('cache_flush', static::KIND . '/'); }
    public function lock($name, $seconds = 0, $owner = null) { return new SharedLock_($this->name_($name), $seconds, $owner); }
    public function restoreLock($name, $owner) { return $this->lock($name, 0, $owner); }
    public function hasSeparateLockStore(): bool { return $this->locks_ !== null; }
    public function flushLocks(): bool { \TlaPhp\unsupported('Flushing the locks of a cache is not modelled'); }
    public function getPrefix() { return $this->prefix_; }
    public function setPrefix($prefix) { $this->prefix_ = (string) $prefix; }
}
/** The lock of these stores: one that waits does it here as long as it may, instead of asking again and again. */
class SharedLock_ extends Lock
{
    public function acquire() { return \TlaPhp\op('lock_get', $this->name, $this->owner, (int) $this->seconds); }
    public function release() { return \TlaPhp\op('lock_release', $this->name, $this->owner); }
    public function forceRelease() { \TlaPhp\op('lock_release', $this->name, null); }
    public function refresh($seconds = null) { return \TlaPhp\op('lock_refresh', $this->name, $this->owner, (int) ($seconds ?? $this->seconds)); }
    protected function getCurrentOwner() { return \TlaPhp\op('cache_lock_owner', $this->name); }
    public function block($seconds, $callback = null)
    {
        $until = null;
        do {
            $answer = \TlaPhp\op('lock_block', $this->name, $this->owner, (int) $this->seconds, (int) $seconds, $until);
            $until = $answer;
        } while (is_int($answer));
        if (!$answer) {
            \TlaPhp\note('A wait for a lock (block()) may time out: whoever has the lock may be slow, unless the lock runs out before the wait does.');
            throw new \Illuminate\Contracts\Cache\LockTimeoutException();
        }
        if (!is_callable($callback)) {
            return true;
        }
        try {
            return $callback();
        } finally {
            $this->release();
        }
    }
}
class FileStore implements \Illuminate\Contracts\Cache\Store, \Illuminate\Contracts\Cache\LockProvider, \Illuminate\Contracts\Cache\CanFlushLocks
{
    use SharedStore_ { put as private write_; }
    const KIND = 'file';
    const IS_SHARED = true;
    public function __construct($files, private $directory, $filePermission = null, $serializableClasses = null) {}
    public function setLockDirectory($directory) { $this->locks_ = $directory; return $this; }
    public function getDirectory() { return $this->directory; }
    public function put($key, $value, $seconds) { return $this->write_($key, $value, $seconds); }
    /** Read and written in two steps: this store can lose what another process adds. */
    public function increment($key, $value = 1)
    {
        $kept = \TlaPhp\op('cache_get', $this->name_($key));
        $seconds = $kept === null ? null : \TlaPhp\op('cache_ttl', $this->name_($key));
        \TlaPhp\op('cache_put', $this->name_($key), (int) $kept + $value, $seconds);
        return (int) $kept + $value;
    }
}
class RedisStore extends TaggableStore implements \Illuminate\Contracts\Cache\LockProvider, \Illuminate\Contracts\Cache\CanFlushLocks
{
    use SharedStore_;
    const KIND = 'redis';
    const IS_SHARED = true;
    public function __construct(private $redis, $prefix = '', private $connection = 'default', $serializableClasses = null) { $this->setPrefix($prefix); }
    public function connection() { return $this->redis->connection($this->connection); }
    public function setConnection($connection) { $this->connection = $connection; }
    public function setLockConnection($connection) { $this->locks_ = $connection === $this->connection ? null : $connection; return $this; }
    public function lockConnection() { return $this->redis->connection($this->locks_ ?? $this->connection); }
    public function getRedis() { return $this->redis; }
}
class MemcachedStore extends TaggableStore implements \Illuminate\Contracts\Cache\LockProvider
{
    use SharedStore_;
    const KIND = 'memcached';
    const IS_SHARED = true;
    public function __construct($memcached, $prefix = '') { $this->setPrefix($prefix); }
}
class MemcachedConnector { public function connect(array $servers, $connectionId = null, array $options = [], array $credentials = []) { return null; } }
class ApcStore extends TaggableStore
{
    use SharedStore_;
    const KIND = 'apc';
    const IS_SHARED = true;
    public function __construct($apc, $prefix = '') { $this->setPrefix($prefix); }
}
}

namespace Illuminate\Session {
/** The sessions of the file driver. Laravel does not lock them: of two requests at once, what the last one saves stays. */
class FileSessionHandler implements \SessionHandlerInterface
{
    const IS_SHARED = true;
    public function __construct($files, private $path, private $minutes) {}
    public function open($savePath, $sessionName): bool { return true; }
    public function close(): bool { return true; }
    public function create_sid(): string { return \Illuminate\Support\Str::random(40); }
    public function validateId($id): bool { return $this->read($id) !== ''; }
    public function read($sessionId): string|false { return \TlaPhp\op('cache_get', "session:{$sessionId}") ?? ''; }
    public function write($sessionId, $data): bool { return \TlaPhp\op('cache_put', "session:{$sessionId}", $data, $this->minutes * 60); }
    public function destroy($sessionId): bool { \TlaPhp\op('cache_forget', "session:{$sessionId}"); return true; }
    public function gc($lifetime): int { return 0; }
}
}

namespace Illuminate\Redis\Connectors {
class PhpRedisConnector implements \Illuminate\Contracts\Redis\Connector
{
    public function connect(array $config, array $options)
    {
        $client = new \Redis();
        return new \Illuminate\Redis\Connections\PhpRedisConnection($client, fn () => $client, $config);
    }
    public function connectToCluster(array $config, array $clusterOptions, array $options) { return $this->connect($config, $options); }
}
class PredisConnector extends PhpRedisConnector
{
    public function connect(array $config, array $options)
    {
        \TlaPhp\note('Redis is reached through Predis here, and the model has the extension: commands that the two write in another way may answer in another way');
        return parent::connect($config, $options);
    }
}
}

namespace Illuminate\Queue\Connectors {
abstract class SharedConnector_ implements ConnectorInterface
{
    public function __construct(...$arguments) {}
    public function connect(array $config) { return new \TlaPhp\Php\App\LaravelQueue($config); }
}
class DatabaseConnector extends SharedConnector_ {}
class RedisConnector extends SharedConnector_ {}
class BeanstalkdConnector extends SharedConnector_ {}
class SqsConnector extends SharedConnector_ {}
}

namespace GuzzleHttp\Handler {
class CurlHandler extends \TlaPhp\Php\App\GuzzleWeb {}
class CurlMultiHandler extends \TlaPhp\Php\App\GuzzleWeb { public function tick(): void {} public function execute(): void {} }
class StreamHandler extends \TlaPhp\Php\App\GuzzleWeb {}
}

namespace Symfony\Component\Mailer\Transport\Smtp {
/** A server of mail that takes every message, unless it is one of the calls that fail. */
class EsmtpTransport extends \Symfony\Component\Mailer\Transport\AbstractTransport
{
    const IS_SHARED = true;
    public function __construct(private string $host = 'localhost', int $port = 0, ?bool $tls = null, ?\Psr\EventDispatcher\EventDispatcherInterface $dispatcher = null, ...$arguments) { parent::__construct($dispatcher); }
    public function __toString(): string { return "smtp://{$this->host}"; }
    public function getStream(): object { return new \stdClass(); }
    public function __call(string $name, array $arguments): static { return $this; }
    protected function doSend(\Symfony\Component\Mailer\SentMessage $message): void { \TlaPhp\Php\App\Mails::take($message->getEnvelope(), $message->getOriginalMessage()); }
}
}

namespace PHPUnit\Framework {
/** A test of the project runs only up to one of its requests: see TlaPhp\Php\App\ProjectTest. What it asserts is real. */
abstract class TestCase extends Assert
{
    private string $name_;
    public function __construct(?string $name = null, array $data = [], $dataName = '') { $this->name_ = $name ?? ''; }
    public function name(): string { return $this->name_; }
    public function getName(bool $withDataSet = true): string { return $this->name_; }
    public static function setUpBeforeClass(): void {}
    public static function tearDownAfterClass(): void {}
    protected function setUp(): void {}
    protected function tearDown(): void {}
    public function expectException(string $exception): void {}
    public function expectExceptionMessage(string $message): void {}
    public function expectExceptionMessageMatches(string $regularExpression): void {}
    public function expectExceptionCode($code): void {}
    public function expectExceptionObject(\Exception $exception): void {}
    public function expectNotToPerformAssertions(): void {}
    public function expectOutputString(string $expectedString): void {}
    protected function createMock(string $type) { \TlaPhp\unsupported("A mock of PHPUnit ({$type}) is not modelled"); }
    protected function createStub(string $type) { \TlaPhp\unsupported("A stub of PHPUnit ({$type}) is not modelled"); }
    public function getMockBuilder(string $type) { \TlaPhp\unsupported("A mock of PHPUnit ({$type}) is not modelled"); }
    public function run_(string $method): void
    {
        // What an assertion says when it fails asks the configuration of PHPUnit how long it may be, and nobody has read one.
        if (property_exists(\PHPUnit\Util\Exporter::class, 'exporter')) {
            \Closure::bind(static fn () => self::$exporter ??= new \SebastianBergmann\Exporter\Exporter(10), null, \PHPUnit\Util\Exporter::class)();
        }
        $data = $this->findData_($method);
        static::setUpBeforeClass();
        $this->setUp();
        \TlaPhp\call($this, $method, $data);
    }
    /** The first of the values that a test is run with. */
    private function findData_(string $method): array
    {
        $about = new \ReflectionMethod($this, $method);
        foreach ($about->getAttributes() as $attribute) {
            $values = $attribute->getArguments();
            switch ($attribute->getName()) {
                case 'PHPUnit\\Framework\\Attributes\\TestWith':
                    return array_values($values)[0];
                case 'PHPUnit\\Framework\\Attributes\\TestWithJson':
                    return json_decode(array_values($values)[0], true);
                case 'PHPUnit\\Framework\\Attributes\\DataProvider':
                    return $this->firstOf_(static::class, array_values($values)[0]);
                case 'PHPUnit\\Framework\\Attributes\\DataProviderExternal':
                    return $this->firstOf_(...array_slice(array_values($values), 0, 2));
                case 'PHPUnit\\Framework\\Attributes\\Depends':
                    \TlaPhp\unsupported('A test that depends on what another one returned is not run');
            }
        }
        return preg_match('/@dataProvider\s+(?:([\w\\\\]+)::)?(\w+)/', (string) $about->getDocComment(), $match) === 1 ? $this->firstOf_($match[1] === '' ? static::class : $match[1], $match[2]) : [];
    }
    private function firstOf_(string $class, string $method): array
    {
        $about = new \ReflectionMethod($class, $method);
        foreach ($about->isStatic() ? $class::$method() : \TlaPhp\call($this, $method, []) as $values) {
            return $values;
        }
        return [];
    }
}
}

namespace Illuminate\Foundation\Testing {
/** The application is the one that every process has, on the model of its database: nothing makes it empty, or keeps it in a transaction. */
abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    use Concerns\InteractsWithContainer, Concerns\MakesHttpRequests, Concerns\InteractsWithAuthentication, Concerns\InteractsWithConsole, Concerns\InteractsWithDatabase, Concerns\InteractsWithExceptionHandling, Concerns\InteractsWithSession, Concerns\InteractsWithTime, Concerns\InteractsWithViews {
        Concerns\MakesHttpRequests::call as call_;
    }
    protected $app;
    protected $afterApplicationCreatedCallbacks = [];
    protected $beforeApplicationDestroyedCallbacks = [];

    protected function setUp(): void
    {
        $this->mockConsoleOutput = false;
        if (!$this->app) {
            $this->refreshApplication();
        }
        $uses = array_flip(class_uses_recursive(static::class));
        $names = array_map(class_basename(...), array_keys($uses));
        if (array_intersect(['RefreshDatabase', 'LazilyRefreshDatabase', 'DatabaseMigrations', 'DatabaseTruncation'], $names) !== []) {
            if (property_exists($this, 'seed') && $this->seed) {
                $this->artisan('db:seed', ['--class' => property_exists($this, 'seeder') && $this->seeder ? $this->seeder : 'Database\\Seeders\\DatabaseSeeder', '--force' => true]);
            }
            foreach (['beforeRefreshingDatabase', 'afterRefreshingDatabase'] as $method) {
                method_exists($this, $method) && $this->{$method}();
            }
        }
        if (in_array('WithoutMiddleware', $names, true)) {
            method_exists($this, 'disableMiddlewareForAllTests') ? $this->disableMiddlewareForAllTests() : $this->withoutMiddleware();
        }
        // How often somebody asks is counted in many steps, which are not what a test is about.
        $this->withoutMiddleware([\Illuminate\Routing\Middleware\ThrottleRequests::class, \Illuminate\Routing\Middleware\ThrottleRequestsWithRedis::class]);
        // In a test nobody has the token of a page, nor the files that a bundler makes.
        foreach ($this->app['router']->getMiddlewareGroups() as $middleware) {
            foreach ($middleware as $one) {
                foreach (['PreventRequestForgery', 'ValidateCsrfToken', 'VerifyCsrfToken'] as $name) {
                    if (is_string($one) && is_a($one, "Illuminate\\Foundation\\Http\\Middleware\\{$name}", true)) {
                        $this->withoutMiddleware($one);
                    }
                }
            }
        }
        method_exists($this, 'withoutVite') && $this->withoutVite();
        foreach ($names as $name) {
            method_exists($this, "setUp{$name}") && $this->{"setUp{$name}"}();
        }
        foreach ($this->afterApplicationCreatedCallbacks as $callback) {
            $callback();
        }
        \Illuminate\Database\Eloquent\Model::setEventDispatcher($this->app['events']);
    }
    protected function refreshApplication() { $this->app = \TlaPhp\Php\App\ProjectTest::getLaravel(); }
    public function afterApplicationCreated(callable $callback) { $this->app ? $callback() : $this->afterApplicationCreatedCallbacks[] = $callback; }
    protected function beforeApplicationDestroyed(callable $callback) { $this->beforeApplicationDestroyedCallbacks[] = $callback; }
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        return \TlaPhp\Php\App\ProjectTest::ask($method, (string) $uri, fn () => $this->call_($method, $uri, $parameters, $cookies, $files, $server, $content));
    }
}
}

namespace Illuminate\Mail\Transport {
/** What a developer has instead of a server of mail, and stands for one. */
class LogTransport implements \Stringable, \Symfony\Component\Mailer\Transport\TransportInterface
{
    public function __construct(protected $logger) {}
    public function send(\Symfony\Component\Mime\RawMessage $message, ?\Symfony\Component\Mailer\Envelope $envelope = null): ?\Symfony\Component\Mailer\SentMessage
    {
        $sent = new \Symfony\Component\Mailer\SentMessage($message, $envelope ?? \Symfony\Component\Mailer\Envelope::create($message));
        \TlaPhp\Php\App\Mails::take($sent->getEnvelope(), $message);
        return $sent;
    }
    public function logger() { return $this->logger; }
    public function __toString(): string { return 'log'; }
}
}

namespace Symfony\Component\Mailer\Transport {
class SendmailTransport extends Smtp\EsmtpTransport
{
    public function __construct(?string $command = null, ?\Psr\EventDispatcher\EventDispatcherInterface $dispatcher = null, ...$arguments) { parent::__construct('sendmail', 0, null, $dispatcher); }
}
}

namespace DebugKit {
class DebugKitPlugin extends \Cake\Core\BasePlugin
{
    protected ?string $name = 'DebugKit';
    protected bool $bootstrapEnabled = false;
    protected bool $consoleEnabled = false;
    protected bool $middlewareEnabled = false;
    protected bool $servicesEnabled = false;
    protected bool $routesEnabled = false;
    protected bool $eventsEnabled = false;
    public function initialize(): void { $this->path = \TlaPhp\root() . '/vendor/cakephp/debug_kit/'; }
}
class Plugin extends DebugKitPlugin {}
}
