<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the stand-ins of Laravel cannot answer as Laravel does is refused, with a message that says why. */
final class LaravelRefusalsTest extends TestCase
{
    use RunsScenarioCode;

    /** @return iterable<string, array{string, string, string}> */
    public static function provideRefusals(): iterable
    {
        $redis = '\Illuminate\Support\Facades\Redis';
        yield 'BLPOP' => ['', "{$redis}::blpop('l', 1);", 'BLPOP waits for an item'];
        yield 'WATCH' => ['', "{$redis}::watch('k');", 'WATCH is not modelled'];
        yield 'SPOP with a count' => ['', "{$redis}::sadd('s', 1, 2, 3); {$redis}::spop('s', 2);", 'SPOP with a count of more than one'];
        yield 'SCAN' => ['', "{$redis}::scan(0);", 'SCAN is not modelled'];
        yield 'a script of its own' => ['', "{$redis}::eval('return 1', 0);", 'This script in Redis is not modelled'];
        yield 'a command inside a transaction that is not held' => ['', "{$redis}::transaction(fn (\$tx) => \$tx->publish('c', 'x'));", 'RedisManager::publish() is not modelled'];
        yield 'a second connection' => ['', "{$redis}::connection('cache')->get('k');", 'Only the default connection of Redis is modelled'];
        yield 'a path as an uploaded file' => ['', "\Illuminate\Support\Facades\Storage::putFile('a', 'x');", 'with something else than an uploaded file is not modelled'];
        yield 'a command that is not there' => ['', '\Illuminate\Support\Facades\Artisan::call("migrate");', 'The command migrate is not in app/Console/Commands'];
        yield 'the place of a file' => ['', "\Illuminate\Support\Facades\Storage::path('a');", 'path() is a place on the disk of one server'];
        yield 'a formatter of Faker that is not there' => ['', 'fake()->unknownFormatter();', 'The Faker formatter unknownFormatter() is not modelled'];
        yield 'a batch inside a chain' => ['class Step implements \Illuminate\Contracts\Queue\ShouldQueue { use \Illuminate\Bus\Batchable, \Illuminate\Bus\Queueable; public function handle() {} }', '\Illuminate\Support\Facades\Bus::chain([new Step(), \Illuminate\Support\Facades\Bus::batch([new Step()])])->dispatch();', 'A batch inside a chain is not modelled'];
        yield 'a closure that uses a variable by reference' => ['', '$n = 0; dispatch(function () use (&$n) { $n++; });', 'A closure that uses a variable by reference'];
        yield 'another language of Carbon' => ['', '\Illuminate\Support\Carbon::now()->locale("fr");', 'The language fr of Carbon is not modelled'];
        yield 'a token of isoFormat that is not there' => ['', '\Illuminate\Support\Carbon::now()->isoFormat("YYYY Y");', 'The token Y of isoFormat() is not modelled'];
        yield 'tags of the memo of the cache' => ['', "\Illuminate\Support\Facades\Cache::memo()->tags(['a']);", 'Cache::memo()->tags() is not modelled'];
        yield 'rebinding in the container' => ['', '\Illuminate\Support\Facades\App::rebinding("x", fn () => 1);', 'rebinding() is not modelled'];
        yield 'a resource collection of a paginator' => ['', '\Illuminate\Http\Resources\Json\JsonResource::collection(new \Illuminate\Pagination\LengthAwarePaginator([], 0, 5));', 'A resource collection of a paginator is not modelled'];
        yield 'a channel of notifications that is not there' => ['class N extends \Illuminate\Notifications\Notification { public function via($n) { return ["telegram"]; } }', '(new \Illuminate\Notifications\AnonymousNotifiable())->notify(new N());', 'The notification channel telegram is not modelled'];
        yield 'an insert of a factory' => ['class Wrong extends \Illuminate\Database\Eloquent\Factories\Factory { public function definition() { return []; } }', '(new Wrong())->insert([]);', 'insert() of a factory is not modelled'];
    }

    #[DataProvider('provideRefusals')]
    public function testRefusesWhatItCannotDo(string $before, string $code, string $message): void
    {
        $this->addFile('composer.json', '{"require": {"laravel/framework": "^13.0"}}');
        $this->addFile('config/cache.php', "<?php return ['default' => 'redis', 'stores' => ['redis' => ['driver' => 'redis']]];");
        try {
            $report = $this->runCode("#[Scenario] class S { #[Process] public function run(): void { {$code} } }", before: $before);
        } catch (\TlaPhp\Php\PhpSourceError $error) {
            self::assertStringContainsString($message, $error->getMessage());

            return;
        }
        self::fail($report->toText());
    }

    public function testAJobThatIsNotBatchableIsAnErrorOfTheApplication(): void
    {
        $this->addFile('composer.json', '{"require": {"laravel/framework": "^13.0"}}');
        $report = $this->runCode('#[Scenario] class S { #[Process] public function run(): void { \Illuminate\Support\Facades\Bus::batch([new Plain()]); } } class Plain {}');
        self::assertStringContainsString('Attempted to batch job [App\Plain], but it does not use the Batchable trait.', $report->toText());
    }

    public function testNamesTheQueueThatItDoesNotTellApart(): void
    {
        $this->addFile('composer.json', '{"require": {"laravel/framework": "^13.0"}}');
        $this->addFile('config/queue.php', "<?php return ['default' => 'database', 'connections' => ['database' => ['driver' => 'database', 'queue' => 'default']]];");
        $report = $this->runCode('#[Scenario] class S { #[Process] public function run(): void { dispatch(new Job())->onQueue("mail"); } } class Job implements \Illuminate\Contracts\Queue\ShouldQueue { use \Illuminate\Bus\Queueable; public function handle() {} }');
        self::assertStringContainsString("The queue 'mail' is not told apart from the others", $report->toText());
    }
}
