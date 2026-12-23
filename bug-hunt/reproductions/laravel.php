<?php
/** The findings about Laravel, on the real framework: see README.md. php laravel.php [part of an id] */
require __DIR__ . '/common.inc.php';
$loader = require (getenv('LARAVEL_APP') ?: __DIR__ . '/laravel') . '/vendor/autoload.php';
if ($source = getenv('LARAVEL_SOURCE')) {
    $I = "{$source}/src/Illuminate";
    $loader->setPsr4('Illuminate\\', [$I]);
    $loader->setPsr4('Illuminate\\Support\\', ["{$I}/Macroable", "{$I}/Collections", "{$I}/Conditionable", "{$I}/Reflection", "{$I}/Support"]);
}

use Illuminate\Bus\Batchable; use Illuminate\Bus\Queueable; use Illuminate\Bus\DebounceLock;
use Illuminate\Cache\ArrayStore; use Illuminate\Cache\DatabaseStore; use Illuminate\Cache\FileStore; use Illuminate\Cache\RateLimiter; use Illuminate\Cache\RedisStore; use Illuminate\Cache\Repository;
use Illuminate\Container\Container; use Illuminate\Contracts\Queue\ShouldBeUnique; use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing; use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model; use Illuminate\Filesystem\Filesystem; use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Events\JobFailed; use Illuminate\Queue\InteractsWithQueue; use Illuminate\Queue\SerializesModels; use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Carbon; use Illuminate\Support\Facades\Bus; use Illuminate\Support\Facades\Cache; use Illuminate\Support\Facades\DB; use Illuminate\Support\Facades\Schema;

final class Seen { public static array $log = []; }

// An application with SQLite, a database queue, and Redis for what needs it
@mkdir($base = sys_get_temp_dir() . '/app-' . getmypid() . '/storage/logs', 0777, true);
$base = dirname($base, 2);
$app = new Illuminate\Foundation\Application($base);
$app->instance('config', new Illuminate\Config\Repository([
    'app' => ['key' => str_repeat('k', 32), 'cipher' => 'AES-256-CBC', 'env' => 'testing', 'debug' => true, 'timezone' => 'UTC'],
    'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']],
        'redis' => ['client' => 'predis', 'default' => ['host' => getenv('REDIS_HOST') ?: '127.0.0.1', 'port' => 6379, 'database' => 0]]],
    'cache' => ['default' => 'array', 'prefix' => '', 'stores' => ['array' => ['driver' => 'array'], 'redis' => ['driver' => 'redis', 'connection' => 'default']]],
    'queue' => ['default' => 'database', 'connections' => ['database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90, 'connection' => null]],
        'batching' => ['database' => 'sqlite', 'table' => 'job_batches'], 'failed' => ['driver' => 'database-uuids', 'database' => 'sqlite', 'table' => 'failed_jobs']],
    'logging' => ['default' => 'null', 'channels' => ['null' => ['driver' => 'monolog', 'handler' => Monolog\Handler\NullHandler::class]]],
]));
$app->singleton(Illuminate\Contracts\Debug\ExceptionHandler::class, fn () => new class implements Illuminate\Contracts\Debug\ExceptionHandler {
    public function report(Throwable $e) { Seen::$log[] = 'reported ' . class_basename($e); } public function shouldReport(Throwable $e) { return true; }
    public function render($r, Throwable $e) {} public function renderForConsole($o, Throwable $e) {}
});
Illuminate\Support\Facades\Facade::setFacadeApplication($app);
foreach ([Illuminate\Log\Context\ContextServiceProvider::class, Illuminate\Database\DatabaseServiceProvider::class, Illuminate\Cache\CacheServiceProvider::class, Illuminate\Redis\RedisServiceProvider::class,
    Illuminate\Filesystem\FilesystemServiceProvider::class, Illuminate\Encryption\EncryptionServiceProvider::class, Illuminate\Bus\BusServiceProvider::class, Illuminate\Queue\QueueServiceProvider::class] as $provider) {
    $app->register($provider);
}
$app->boot();
Schema::create('jobs', function ($t) { $t->id(); $t->string('queue'); $t->longText('payload'); $t->unsignedTinyInteger('attempts'); $t->unsignedInteger('reserved_at')->nullable(); $t->unsignedInteger('available_at'); $t->unsignedInteger('created_at'); });
Schema::create('job_batches', function ($t) { $t->string('id')->primary(); $t->string('name'); $t->integer('total_jobs'); $t->integer('pending_jobs'); $t->integer('failed_jobs'); $t->longText('failed_job_ids'); $t->mediumText('options')->nullable(); $t->integer('cancelled_at')->nullable(); $t->integer('created_at'); $t->integer('finished_at')->nullable(); });
Schema::create('failed_jobs', function ($t) { $t->id(); $t->string('uuid')->unique(); $t->text('connection'); $t->text('queue'); $t->longText('payload'); $t->longText('exception'); $t->timestamp('failed_at')->useCurrent(); });
Schema::create('cache', function ($t) { $t->string('key')->primary(); $t->mediumText('value'); $t->integer('expiration'); });
Schema::create('cache_locks', function ($t) { $t->string('key')->primary(); $t->string('owner'); $t->integer('expiration'); });
Schema::create('invoices', function ($t) { $t->id(); });
// What `queue:work` does when a job fails
$app['events']->listen(JobFailed::class, fn (JobFailed $e) => $app['queue.failer']->log($e->connectionName, $e->job->getQueue(), $e->job->getRawBody(), $e->exception));

function work(int $times = 1): void
{
    global $app;
    for ($i = 0; $i < $times; $i++) { $app['queue.worker']->runNextJob('database', 'default', new WorkerOptions(sleep: 0, maxTries: 1)); }
}
function waiting(): int { return DB::table('jobs')->count(); }

class Invoice extends Model { public $timestamps = false; }
class ReleaseIt { public function handle($job, $next) { $job->release(0); } }
trait AJob { use Dispatchable, InteractsWithQueue, Queueable, SerializesModels; }
class UntilProcessing implements ShouldQueue, ShouldBeUniqueUntilProcessing { use AJob; public $tries = 1; public function middleware() { return [new ReleaseIt]; } public function handle() { Seen::$log[] = 'ran'; } }
class PlainUnique implements ShouldQueue, ShouldBeUnique { use AJob; public $tries = 1; public function middleware() { return [new ReleaseIt]; } public function handle() { Seen::$log[] = 'ran'; } }
class OfInvoice implements ShouldQueue, ShouldBeUnique { use AJob; public $tries = 1; public function __construct(public Invoice $invoice) {} public function uniqueId() { return 'tenant-1'; } public function middleware() { return [new ReleaseIt]; } public function handle() {} }
class InBatch implements ShouldQueue { use AJob, Batchable; public static bool $fails = false; public $tries = 1; public function __construct(public string $name) {}
    public function handle() { if ($this->name === 'A' && self::$fails) { throw new RuntimeException('A fails'); } Seen::$log[] = "{$this->name} ran"; } }
#[Illuminate\Queue\Attributes\DebounceFor(30, maxWait: 600)]
class Debounced implements ShouldQueue { use AJob; }

/** A cache whose every operation is a point where another process may run. */
class Steps extends Repository
{
    public function add($k, $v, $ttl = null) { pause(); return parent::add($k, $v, $ttl); }
    public function increment($k, $v = 1) { pause(); return parent::increment($k, $v); }
    public function put($k, $v, $ttl = null) { pause(); return parent::put($k, $v, $ttl); }
}
/** Files where another process may run after a file was read. */
class StepFiles extends Filesystem { public function get($path, $lock = false) { $r = parent::get($path, $lock); pause(); return $r; } }

finding('L1', 'A ShouldBeUniqueUntilProcessing job that fails before it starts keeps its lock', function () {
    foreach ([UntilProcessing::class => 'until processing', PlainUnique::class => 'control: ShouldBeUnique'] as $job => $name) {
        $job::dispatch(); $first = waiting();
        work(2); // released by the middleware; then the tries are used up, and it fails
        yield "{$name}: jobs waiting after dispatch, and after two attempts" => [$first, waiting()];
        yield "{$name}: jobs waiting after dispatching it again [1 expected]" => (function () use ($job) { $job::dispatch(); return waiting(); })();
        DB::table('jobs')->delete();
    }
});
finding('L2', 'The unique lock stays when the model of the failed job was deleted', function () {
    foreach ([true, false] as $deleted) {
        Cache::flush(); Cache::store()->getStore()->locks = [];
        $invoice = new Invoice; $invoice->save();
        OfInvoice::dispatch($invoice); work(1);
        if ($deleted) { $invoice->delete(); }
        work(1); $left = waiting();
        $other = new Invoice; $other->save(); OfInvoice::dispatch($other);
        yield ($deleted ? 'model deleted' : 'control: model kept') . ': waiting after the failure, and after a new dispatch [0, 1]' => [$left, waiting()];
        DB::table('jobs')->delete();
    }
});
finding('L3', 'Retrying a failed job of a running batch: `finally` runs early, failed_jobs stays', function () use ($app) {
    foreach ([true, false] as $fails) {
        Seen::$log = []; InBatch::$fails = $fails;
        $batch = Bus::batch([new InBatch('A'), new InBatch('B'), new InBatch('C')])->allowFailures()->finally(function () { Seen::$log[] = 'FINALLY'; })->dispatch();
        work(1);
        $queue = $app['queue']->connection('database');
        [$b, $c] = [$queue->pop(), $queue->pop()]; // two more workers took B and C
        if ($fails) {
            InBatch::$fails = false;
            $retry = new Illuminate\Queue\Console\RetryCommand; $retry->setLaravel($app);
            $retry->run(new Symfony\Component\Console\Input\ArrayInput(['id' => $app['queue.failer']->ids()]), new Symfony\Component\Console\Output\NullOutput);
            work(1);
        }
        $app['queue.worker']->process('database', $b, new WorkerOptions); $app['queue.worker']->process('database', $c, new WorkerOptions);
        $end = $batch->fresh();
        yield ($fails ? 'A failed and was retried' : 'control: nothing failed') . ': order' => array_values(array_diff(Seen::$log, ['reported RuntimeException']));
        yield '  at the end: pending, failedJobs, failedJobIds' => [$end->pendingJobs, $end->failedJobs, $end->failedJobIds];
        DB::table('jobs')->delete(); DB::table('failed_jobs')->delete();
    }
});
finding('L4', 'DebounceFor(30, maxWait: 600): one dispatch every 20 seconds for an hour', function () {
    foreach ([600, 200] as $maxWait) {
        $lock = new DebounceLock(new Repository(new ArrayStore)); $forced = [];
        for ($t = 0; $t <= 3600; $t += 20) {
            Carbon::setTestNow(Carbon::createFromTimestamp(1_800_000_000 + $t));
            if ($lock->acquire(new Debounced, 30, $maxWait)['maxWaitExceeded']) { $forced[] = $t; }
        }
        yield ($maxWait === 600 ? '' : 'control: ') . "maxWait {$maxWait}: times it was forced to run, first at second" => [count($forced), $forced[0] ?? null];
    }
    Carbon::setTestNow();
});
finding('L5', 'FileStore: reading an expired lock deletes the one another process just took', function () use ($base) {
    foreach ([true, false] as $race) {
        $process = fn () => new FileStore(new StepFiles, "{$base}/locks" . (int) $race); $held = [];
        Carbon::setTestNow($now = Carbon::createFromTimestamp(1_800_000_000));
        $a = $process()->lock('import', 2); $a->acquire();
        Carbon::setTestNow($now->copy()->addSeconds(3)); // the lease of A is over
        interleave([
            'A' => fn () => $a->release(),
            'B' => function () use ($process, &$held) { $held['B'] = $process()->lock('import', 60)->acquire(); },
            'C' => function () use ($process, &$held) { $held['C'] = $process()->lock('import', 60)->acquire(); },
        ], $race ? ['A', 'B', 'A', 'C'] : ['A', 'A', 'B', 'C']);
        yield ($race ? 'B takes the lock while A is releasing' : 'control: B takes it after A released') . ': who holds it' => array_keys(array_filter($held));
    }
    Carbon::setTestNow();
});
finding('L6', 'RateLimiter on Redis: two first hits at the same time', function () {
    foreach ([['P1', 'P1', 'P2', 'P2', 'P1', 'P2', 'P2', 'P1', 'P2'], ['P1', 'P1', 'P1', 'P1', 'P1', 'P2', 'P2']] as $i => $order) {
        Cache::store('redis')->flush();
        $hit = fn () => (new RateLimiter(new Steps(Cache::store('redis')->getStore())))->increment('login', 60);
        $result = interleave(['P1' => $hit, 'P2' => $hit], $order);
        ksort($result);
        yield ($i ? 'control: one after the other' : 'interleaved') . ': answers, and attempts() afterwards [2 expected]' => [$result, (new RateLimiter(Cache::store('redis')))->attempts('login')];
    }
});
finding('L7', 'An expired lock: isLocked(), isOwnedByCurrentProcess(), release()', function () {
    Carbon::setTestNow($now = Carbon::createFromTimestamp(1_800_000_000));
    foreach (['array' => new ArrayStore, 'control: database' => new DatabaseStore(DB::connection(), 'cache')] as $name => $store) {
        Carbon::setTestNow($now); $lock = $store->lock('foo', 10); $lock->acquire(); Carbon::setTestNow($now->copy()->addSeconds(11));
        yield $name => [$lock->isLocked(), $lock->isOwnedByCurrentProcess(), $lock->release()];
    }
    Carbon::setTestNow();
});
finding('L8', 'Cache::memo()->add() over a value that another process added', function () {
    Cache::store('redis')->flush();
    $memo = Cache::memo('redis'); $memo->get('once');
    Cache::store('redis')->add('once', 'other', 60);
    yield 'memo()->add() [false expected], and the value in Redis [other]' => [$memo->add('once', 'mine', 60), Cache::store('redis')->get('once')];
    yield 'control: add() without memo()' => Cache::store('redis')->add('once', 'mine', 60);
});
finding('L9', 'DatabaseStore::increment() on an expired row', function () {
    Carbon::setTestNow($now = Carbon::createFromTimestamp(1_800_000_000));
    foreach (['database' => new DatabaseStore(DB::connection(), 'cache'), 'control: array' => new ArrayStore] as $name => $store) {
        Carbon::setTestNow($now); $store->put('n', 7, 10); Carbon::setTestNow($now->copy()->addSeconds(11));
        yield "{$name}: increment() after 7 expired, then get()" => [$store->increment('n'), $store->get('n')];
    }
    Carbon::setTestNow();
});
finding('L10', 'Limiters: block() in whole seconds, limit(0), availableIn()', function () use ($app) {
    $redis = $app['redis']; $redis->connection()->flushdb();
    $times = [];
    foreach ([0.05, 0.9] as $start) { // where in the second the wait begins
        usleep((int) (1e6 * fmod($start + 1 - fmod(microtime(true), 1), 1)));
        $redis->connection()->flushdb();
        $redis->funnel('f')->limit(1)->releaseAfter(60)->block(0)->then(function () use ($redis, &$times, $start) {
            $t = microtime(true);
            $redis->funnel('f')->limit(1)->releaseAfter(60)->block(1)->then(fn () => null, fn () => null);
            $times["from .{$start}"] = round(microtime(true) - $t, 2);
        });
    }
    yield 'block(1) on a taken funnel gave up after (seconds)' => $times;
    $redis->connection()->flushdb(); $in = 0; $most = 0;
    $enter = function () use (&$enter, &$in, &$most, $redis) {
        $most = max($most, ++$in);
        if ($in < 5) { $redis->funnel('zero')->limit(0)->releaseAfter(60)->block(0)->then($enter, fn () => null); }
        $in--;
    };
    $redis->funnel('zero')->limit(0)->releaseAfter(60)->block(0)->then($enter, fn () => null);
    yield 'Redis funnel, limit(0): inside at the same time [0 expected]' => $most;
    $limiter = new RateLimiter(Cache::store('redis')); $limiter->hit('k', 2); $seen = null;
    for ($t = microtime(true); microtime(true) - $t < 3; usleep(20000)) { if ($limiter->tooManyAttempts('k', 1) && $limiter->availableIn('k') === 0) { $seen = true; break; } }
    yield 'availableIn() is 0 while tooManyAttempts() is true' => (bool) $seen;
});
finding('L11', 'ArrayStore::touch() and integer keys', function () {
    foreach (['1', 'one'] as $key) {
        $store = new ArrayStore; $store->put($key, 'first', 60); $store->put('a', 'A', 60); $store->touch('a', 60);
        yield ($key === '1' ? '' : 'control: ') . "put('{$key}'), put('a'), touch('a'): get('{$key}'), get('0')" => [$store->get($key), $store->get('0')];
    }
});
interface Mailer {} class RealMailer implements Mailer {} class OtherMailer implements Mailer {} class Consumer { public function __construct(public Mailer $m) {} }
finding('L12', 'Container::bind() and a stale alias', function () {
    foreach ([true, false] as $aliased) {
        $c = new Container;
        if ($aliased) { $c->alias(Mailer::class, 'mailer'); }
        $c->bind(Mailer::class, RealMailer::class); $c->bind('mailer', OtherMailer::class); // `mailer` is no alias any more
        $c->when(Consumer::class)->needs('mailer')->give(OtherMailer::class);
        yield ($aliased ? 'alias replaced by a binding' : 'control: never an alias') . ': what the Consumer of Mailer gets [RealMailer]' => $c->make(Consumer::class)->m::class;
    }
});
finding('L13', 'MessageBag::add() compares loosely', function () {
    $b = new Illuminate\Support\MessageBag; $b->add('k', '10'); $b->add('k', '1e1'); $b->add('k', '10a');
    yield "added '10', '1e1', '10a'" => $b->get('k');
});
finding('L14', 'After-commit callbacks of a nested transaction run first', function () {
    foreach ([true, false] as $nested) {
        Seen::$log = [];
        DB::transaction(function () use ($nested) {
            DB::afterCommit(function () { Seen::$log[] = 'first'; });
            $second = fn () => DB::afterCommit(function () { Seen::$log[] = 'second'; });
            $nested ? DB::transaction($second) : $second();
        });
        yield ($nested ? 'second one inside a nested transaction' : 'control: the same transaction') . ': order' => Seen::$log;
    }
});
echo "\nLaravel ", Illuminate\Foundation\Application::VERSION, ' ', (new ReflectionClass(ArrayStore::class))->getFileName(), ', PHP ', PHP_VERSION, "\n";
