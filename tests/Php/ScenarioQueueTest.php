<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** How long a worker may keep a job, and how long a process may keep a lock. */
final class ScenarioQueueTest extends TestCase
{
    use RunsScenarioCode;

    private const string YII = <<<'PHP'
        class Slow extends \yii\base\BaseObject implements \yii\queue\JobInterface { public function execute($queue) { Model::record('starts'); BODY } }
        #[Scenario(workers: WORKERS)] class S {
            public function boot(): void { new \yii\web\Application(['components' => ['db' => ['dsn' => 'mysql:host=db'], 'queue' => QUEUE]]); }
            #[Process] public function push(): void { \Yii::$app->queue->push(new Slow()); }
            #[AtEnd] public function ok(): bool { return count(Model::recorded('starts')) === COUNT; }
        }
        PHP;

    private static function yii(string $body, string $queue, int $count = 1, int $workers = 2): string
    {
        return str_replace(['BODY', 'QUEUE', 'COUNT', 'WORKERS'], [$body, $queue, (string) $count, (string) $workers], self::YII);
    }

    private static function laravel(string $config, string $more = '', string $body = 'sleep(100);'): array
    {
        return [
            "#[Scenario(workers: 2)] class S {
                #[Process] public function push(): void { Slow::dispatch(); }
                #[AtEnd] public function ok(): bool { return count(Model::recorded('starts')) === 1; }
            }",
            "class Slow implements \\Illuminate\\Contracts\\Queue\\ShouldQueue { use \\Illuminate\\Foundation\\Queue\\Queueable; public \$tries = 5; {$more} public function handle(): void { Model::record('starts'); {$body} } }",
            ['config/queue.php' => "<?php return ['default' => 'main', 'connections' => ['main' => {$config}]];"],
        ];
    }

    private static function symfony(string $dsn, string $options = ''): array
    {
        return [
            '#[Scenario(workers: 2)] class S {
                #[Process] public function push(\Symfony\Component\Messenger\MessageBusInterface $bus): void { $bus->dispatch(new Slow()); }
                #[AtEnd] public function ok(): bool { return count(Model::recorded("starts")) === 1; }
            }',
            'final class Slow {} #[\Symfony\Component\Messenger\Attribute\AsMessageHandler] final class H { public function __invoke(Slow $m): void { Model::record("starts"); sleep(100); } }',
            ['config/packages/messenger.yaml' => "framework:\n    messenger:\n        transports:\n            async:\n                dsn: '{$dsn}'\n{$options}        routing:\n            App\\Slow: async\n"],
        ];
    }

    /** @return iterable<string, array{string, string, array<string, string>, string}> */
    public static function provideLeases(): iterable
    {
        $slow = 'sleep(40);';
        yield 'Yii 2: a job longer than its ttr' => [self::yii($slow, "['class' => 'yii\\queue\\db\\Queue', 'attempts' => 3, 'ttr' => 10]"), '', [], 'violation'];
        yield 'Yii 2: a job shorter than its ttr' => [self::yii($slow, "['class' => 'yii\\queue\\db\\Queue', 'attempts' => 3, 'ttr' => 100]"), '', [], 'ok'];
        yield 'Yii 2: the ttr is 300 without a setting' => [self::yii($slow, "['class' => 'yii\\queue\\redis\\Queue', 'attempts' => 3]"), '', [], 'ok'];
        yield 'Yii 2: RabbitMQ gives a job to one worker' => [self::yii($slow, "['class' => 'yii\\queue\\amqp_interop\\Queue', 'attempts' => 3, 'ttr' => 10]"), '', [], 'ok'];
        yield 'Yii 2: the job itself has the ttr' => [
            str_replace(['implements \yii\queue\JobInterface {', "\$this->x"], ['implements \yii\queue\RetryableJobInterface { public function getTtr() { return 10; } public function canRetry($attempt, $error) { return $attempt < 3; }', ''], self::yii($slow, "['class' => 'yii\\queue\\db\\Queue']")), '', [], 'violation',
        ];
        yield 'Laravel: longer than retry_after' => [...self::laravel("['driver' => 'redis', 'retry_after' => 90]"), 'violation'];
        yield 'Laravel: shorter than retry_after' => [...self::laravel("['driver' => 'database', 'retry_after' => 200]"), 'ok'];
        yield 'Laravel: 60 seconds when the connection does not say' => [...self::laravel("['driver' => 'database']"), 'violation'];
        yield 'Messenger: an hour without a setting' => [...self::symfony('doctrine://default'), 'ok'];
        yield 'Messenger: in the DSN' => [...self::symfony('doctrine://default?redeliver_timeout=60'), 'violation'];
        yield 'Messenger: in the options' => [...self::symfony('redis://localhost:6379/messages', "                options:\n                    redeliver_timeout: 60\n"), 'violation'];
        yield 'Messenger: RabbitMQ has none' => [...self::symfony('amqp://localhost', "                options:\n                    redeliver_timeout: 60\n"), 'ok'];
    }

    /** @param array<string, string> $files */
    #[DataProvider('provideLeases')]
    public function testAJobThatTakesTooLongGoesToAnotherWorker(string $code, string $before, array $files, string $status): void
    {
        foreach ($files as $path => $text) {
            $this->addFile($path, $text);
        }
        $report = $this->runCode($code, before: $before);
        self::assertSame($status, $report->status, $report->toText());
        $status === 'violation' && self::assertMatchesRegularExpression('/takes Slow from the queue, as worker #\d .* had it for more than \d+ s/', $report->toText());
    }

    public function testOneWorkerIsToldWhatTwoWouldDo(): void
    {
        $report = $this->runCode(self::yii('sleep(40);', "['class' => 'yii\\queue\\db\\Queue', 'attempts' => 3, 'ttr' => 10]", workers: 1));
        self::assertSame('ok', $report->status, $report->toText());
        self::assertStringContainsString('The job Slow can run for longer than its ttr of 10 s, and the queue then gives it to another worker too. This scenario has only one', $report->toText());
        self::assertStringContainsString('One worker takes the jobs (#[Scenario(workers: 2)] has two).', $report->toText());
    }

    public function testSaysThatTheTimeoutOfAWorkerIsNotModelled(): void
    {
        [$code, $before, $files] = self::laravel("['driver' => 'redis', 'retry_after' => 500]", 'public $timeout = 30;');
        $this->addFile('config/queue.php', $files['config/queue.php']);
        $report = $this->runCode($code, before: $before);
        self::assertSame('ok', $report->status, $report->toText());
        self::assertStringContainsString('longer than its timeout of 30 s', $report->toText());
    }

    /** What a worker without --tries does not run again would hide a race from who uses --tries. */
    public function testASecondDeliveryThatLaravelDoesNotRunIsSaid(): void
    {
        [$code, $before] = self::laravel("['driver' => 'redis']", body: '');
        $settings = ['redeliveries' => 1];
        $report = $this->runCode($code, $settings, $before);
        self::assertSame('violation', $report->status, $report->toText());
        self::assertStringNotContainsString('did not run', $report->toText());
        $report = $this->runCode($code, $settings, str_replace('public $tries = 5;', '', $before));
        self::assertSame('ok', $report->status, $report->toText());
        self::assertStringContainsString('WARNING: a second delivery of App\\Slow did not run', $report->toText());
        self::assertStringNotContainsString('WARNING', $this->runCode($code, before: str_replace('public $tries = 5;', '', $before))->toText());
    }

    public function testAJobOfYiiThatFailedWaitsForTheEndOfItsTtr(): void
    {
        $code = self::yii('Model::record("at", time()); if (count(Model::recorded("starts")) < 2) { throw new \RuntimeException("no"); }', "['class' => 'yii\\queue\\db\\Queue', 'attempts' => 3, 'ttr' => 50]", 2);
        $code = str_replace('=== 2; }', '=== 2 && Model::recorded("at")[1] - Model::recorded("at")[0] >= 50; }', $code);
        $report = $this->runCode($code);
        self::assertSame('ok', $report->status, $report->toText());
        self::assertSame('violation', $this->runCode(str_replace('>= 50', '> 60', $code))->status);
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideEvents(): iterable
    {
        yield 'a job that is done' => ["0", "'after exec 7'"];
        yield 'a handler that ends the attempts' => ["1", "'error no true'"];
    }

    #[DataProvider('provideEvents')]
    public function testTheEventsOfTheQueueOfYii(string $fails, string $last): void
    {
        $code = str_replace(['FAILS', 'LAST'], [$fails, $last], <<<'PHP'
            class Job extends \yii\base\BaseObject implements \yii\queue\JobInterface { public $fails = 0; public function execute($queue) { Model::record('log', 'run'); if ($this->fails) { throw new \RuntimeException('no'); } return 7; } }
            #[Scenario(delays: [60])] class S {
                public function boot(): void {
                    new \yii\web\Application(['components' => ['db' => ['dsn' => 'mysql:host=db'], 'queue' => ['class' => 'yii\queue\db\Queue', 'attempts' => 5, 'ttr' => 10,
                        'on beforePush' => function ($e) { Model::record('log', "before push {$e->ttr} {$e->delay}"); if ($e->delay === 5) { $e->handled = true; } },
                        'on afterPush' => function ($e) { Model::record('log', 'after push ' . gettype($e->id)); },
                        'on beforeExec' => function ($e) { Model::record('log', "before exec {$e->attempt}"); },
                        'on afterExec' => function ($e) { Model::record('log', "after exec {$e->result}"); },
                        'on afterError' => function ($e) { Model::record('log', "error {$e->error->getMessage()} " . json_encode($e->retry)); $e->retry = false; },
                    ]]]);
                }
                #[Process] public function push(): void {
                    $queue = \Yii::$app->queue;
                    Model::record('log', $queue->delay(5)->push(new Job()));
                    try { $queue->ttr(-1)->push(new Job()); } catch (\yii\base\InvalidArgumentException) { Model::record('log', 'refused'); }
                    $queue->ttr(20)->push(new Job(['fails' => FAILS]));
                }
                #[AtEnd] public function ok(): bool { return Model::recorded('log') === ['before push 10 5', null, 'before push -1 0', 'refused', 'before push 20 0', 'after push string', 'before exec 1', 'run', LAST]; }
            }
            PHP);
        $report = $this->runCode($code);
        self::assertSame('ok', $report->status, $report->toText());
    }

    /** @return iterable<string, array{string, array<string, string>, string}> */
    public static function provideLocks(): iterable
    {
        $app = 'new \yii\web\Application(["components" => ["mutex" => ["class" => "CLASS"]]]); $lock = \Yii::$app->mutex; $has = $lock->acquire("job"); $free = fn () => $lock->release("job");';
        yield 'Yii 2 in MySQL' => [str_replace('CLASS', 'yii\mutex\MysqlMutex', $app), [], 'ok'];
        yield 'Yii 2 in files' => [str_replace('CLASS', 'yii\mutex\FileMutex', $app), [], 'ok'];
        yield 'Yii 2 in Redis' => [str_replace('CLASS', 'yii\\\\redis\\\\Mutex', $app), [], 'violation'];
        $symfony = '$lock = \TlaPhp\Php\Container::get()->make(\Symfony\Component\Lock\LockFactory::class)->createLock("job", 30); $has = $lock->acquire(); $free = fn () => $lock->release();';
        yield 'Symfony when nothing says which store' => [$symfony, [], 'violation'];
        yield 'Symfony in files' => [$symfony, ['config/packages/lock.yaml' => "framework:\n    lock: 'flock'\n"], 'ok'];
        yield 'Symfony in Redis' => [$symfony, ['config/packages/lock.yaml' => "framework:\n    lock: '%env(LOCK_DSN)%'\n", '.env' => "LOCK_DSN=redis://localhost\n"], 'violation'];
        yield 'Symfony in PostgreSQL' => [$symfony, ['config/packages/lock.yaml' => "framework:\n    lock: 'postgresql+advisory://app@localhost/app'\n"], 'ok'];
        $given = '$lock = (new \Symfony\Component\Lock\LockFactory(new \Symfony\Component\Lock\Store\STORE(null)))->createLock("job", 30); $has = $lock->acquire(); $free = fn () => $lock->release();';
        yield 'a store of Symfony in files' => [str_replace('STORE', 'FlockStore', $given), [], 'ok'];
        yield 'a store of Symfony in Redis' => [str_replace('STORE', 'RedisStore', $given), [], 'violation'];
    }

    /** @param array<string, string> $files */
    #[DataProvider('provideLocks')]
    public function testOnlySomeLocksRunOut(string $lock, array $files, string $status): void
    {
        foreach ($files as $path => $text) {
            $this->addFile($path, $text);
        }
        $report = $this->runCode('#[Scenario] class S {
            #[Process(times: 2)] public function run(): void { ' . $lock . ' if (!$has) { return; } Model::record("in", 1); sleep(100); Model::step("work"); Model::record("out", 1); $free(); }
            #[Invariant] public function alone(): bool { return count(Model::recorded("in")) - count(Model::recorded("out")) <= 1; }
        }');
        self::assertSame($status, $report->status, $report->toText());
    }

    public function testALockOfAProcessThatDiedIsFree(): void
    {
        $code = '#[Scenario(crashes: CRASHES)] class S {
            public function boot(): void { new \yii\web\Application(["components" => ["mutex" => ["class" => "yii\mutex\MysqlMutex"]]]); }
            private function run(string $name): void { if (\Yii::$app->mutex->acquire("job", 1)) { Model::record("took", $name); Model::step("work"); Model::record("done", $name); \Yii::$app->mutex->release("job"); } }
            #[Process] public function one(): void { $this->run("one"); }
            #[Process] public function two(): void { $this->run("two"); }
            #[AtEnd] public function never(): bool { return Model::recorded("took") !== ["one", "two"] || Model::recorded("done") !== ["two"]; }
        }';
        $report = $this->runCode(str_replace('CRASHES', '1', $code));
        self::assertSame('violation', $report->status, $report->toText());
        self::assertStringContainsString('one: dies here', $report->toText());
        self::assertSame('ok', $this->runCode(str_replace('CRASHES', '0', $code))->status);
    }

    public function testAWorkerThatDiesLeavesTheJobUntilItsLeaseEnds(): void
    {
        [$code, $before, $files] = self::laravel("['driver' => 'redis', 'retry_after' => 90]", '', 'Model::record("at", time()); Model::step("work");');
        $this->addFile('config/queue.php', $files['config/queue.php']);
        $code = str_replace(['#[Scenario(', 'return count(Model::recorded(\'starts\')) === 1;'], ['#[Scenario(crashes: 1, ', '$at = Model::recorded("at"); return count($at) < 2 || $at[1] - $at[0] >= 90;'], $code);
        $report = $this->runCode($code, before: $before);
        self::assertSame('ok', $report->status, $report->toText());
        self::assertSame('violation', $this->runCode(str_replace('>= 90', '> 90', $code), before: $before)->status);
    }
}
