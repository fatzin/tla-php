<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What Laravel does in several steps, what the stand-ins refuse, and what they say in the notes. */
final class LaravelScenariosTest extends TestCase
{
    use RunsScenarioCode;

    private const string CACHE = '\Illuminate\Support\Facades\Cache';

    private function useStore(string $store): void
    {
        $this->addFile('config/cache.php', "<?php return ['default' => '{$store}', 'stores' => ['redis' => ['driver' => 'redis'], 'file' => ['driver' => 'file'], 'database' => ['driver' => 'database'], 'array' => ['driver' => 'array'], 'own' => ['driver' => 'mongodb']]];");
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function provideRaces(): iterable
    {
        $cache = self::CACHE;
        $limiter = '\Illuminate\Support\Facades\RateLimiter';
        yield 'two hits of the rate limiter, one of which is lost' => ['redis', "{$limiter}::hit('login', 60);", "{$limiter}::attempts('login') == 2", 'violation'];
        yield 'an increment of Redis' => ['redis', "{$cache}::increment('n');", "{$cache}::get('n') == 2", 'ok'];
        yield 'an increment of the file store is a read and a write' => ['file', "{$cache}::increment('n');", "{$cache}::get('n') == 2", 'violation'];
        yield 'add() with a time' => ['redis', "if ({$cache}::add('k', 1, 60)) { Model::record('first'); }", 'count(Model::recorded("first")) === 1', 'ok'];
        yield 'add() without a time looks and then writes' => ['redis', "if ({$cache}::add('k', 1)) { Model::record('first'); }", 'count(Model::recorded("first")) === 1', 'violation'];
        yield 'remember()' => ['redis', "{$cache}::remember('k', 60, function () { Model::record('made'); return 1; });", 'count(Model::recorded("made")) === 1', 'violation'];
        yield 'a lock around it' => ['redis', "{$cache}::lock('l', 10)->block(5, fn () => {$cache}::remember('k', 60, function () { Model::record('made'); return 1; }));", 'count(Model::recorded("made")) === 1', 'ok'];
    }

    #[DataProvider('provideRaces')]
    public function testFindsWhatTwoProcessesDoToEachOther(string $store, string $code, string $end, string $status): void
    {
        $this->useStore($store);
        $report = $this->runCode("#[Scenario] class S { #[Process(times: 2)] public function run(): void { {$code} } #[AtEnd] public function ok(): bool { return {$end}; } }");
        self::assertSame($status, $report->status, $report->toText());
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function provideNotes(): iterable
    {
        $cache = self::CACHE;
        yield 'a lock of the array store' => ['array', '', "{$cache}::lock('l', 1)->get();", "A lock of the store 'array' keeps its owner after its time is over"];
        yield 'the array store has no other process' => ['array', '', "{$cache}::put('a', 1);", "The cache store 'array' belongs to one process"];
        yield 'the cache in a transaction' => ['database', '', "\Illuminate\Support\Facades\DB::transaction(fn () => {$cache}::put('a', 1));", "a rollback takes that change back"];
        yield 'tags when no store is said' => ['', '', "{$cache}::tags(['a'])->put('b', 1);", 'Cache::tags() works with the stores redis, memcached and array only'];
        yield 'texts that differ in case' => ['', '', "\Illuminate\Support\Facades\DB::table('users')->insert(['email' => 'Ana@x.com']); \Illuminate\Support\Facades\DB::table('users')->where('email', 'ana@x.com')->exists();", "took 'Ana@x.com' and 'ana@x.com' for the same text"];
        yield 'texts that differ in accents' => ['', '', "\Illuminate\Support\Facades\DB::table('users')->insert(['email' => 'José']); \Illuminate\Support\Facades\DB::table('users')->where('email', 'jose')->exists();", "took 'José' and 'jose' for the same text"];
    }

    #[DataProvider('provideNotes')]
    public function testSaysWhatItDoesNotModel(string $store, string $before, string $code, string $note): void
    {
        $store === '' || $this->useStore($store);
        $report = $this->runCode("#[Scenario] class S { public function setUp(): void { Model::table('users', ['email' => 'string']); } #[Process] public function run(): void { {$code} } }", before: $before);
        self::assertSame('ok', $report->status, $report->toText());
        self::assertStringContainsString($note, $report->toText());
    }

    public function testSaysThatTheTimeZoneOfTheApplicationIsNotUsed(): void
    {
        $this->addFile('config/app.php', "<?php return ['timezone' => 'America/Sao_Paulo'];");
        $report = $this->runCode('#[Scenario] class S { #[Process] public function run(): void { Model::record("at", \Illuminate\Support\Carbon::now()->format("H:i")); } }');
        self::assertStringContainsString('The time zone America/Sao_Paulo of config/app.php is not used', $report->toText());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function provideRefusals(): iterable
    {
        $check = static fn (string $value, string $rule) => "\Illuminate\Support\Facades\Validator::make(['x' => {$value}], ['x' => '{$rule}'])->fails();";
        yield 'a property that a trait has in another way' => ['class Job implements \Illuminate\Contracts\Queue\ShouldQueue { use \Illuminate\Bus\Queueable; public $afterCommit = true; public function handle() {} }', 'dispatch(new Job());', 'define the same property ($afterCommit) in a different way'];
        yield 'an e-mail address with quotes' => ['', $check("'\"a b\"@c.com'", 'email'), 'is an e-mail address is not modelled'];
        yield 'a rule that opens an image' => ['', $check('1', 'dimensions:width=1'), 'dimensions'];
        yield 'a cache driver of the application' => ['', "\Illuminate\Support\Facades\Cache::store('own')->get('a');", 'The cache driver mongodb is not modelled'];
        yield 'Greek in a slug' => ['', "\Illuminate\Support\Str::slug('Αθήνα');", 'is modelled for Latin letters only'];
        yield 'a part of a month' => ['', '\Illuminate\Support\Carbon::now()->addMonths(1.5);', 'A part of a month is not modelled'];
        yield 'days with a change of the clock between them' => ['', "\Illuminate\Support\Carbon::parse('2026-03-28 12:00', 'Europe/Paris')->diffInDays(\Illuminate\Support\Carbon::parse('2026-03-30 12:00', 'Europe/Paris'));", 'a change of the clock'];
        yield 'a second connection beside an open transaction' => ['', '$a = new \PDO("mysql:host=db"); $b = new \PDO("mysql:host=db"); $a->beginTransaction(); $b->query("SELECT 1");', 'A second PDO connection'];
    }

    #[DataProvider('provideRefusals')]
    public function testRefusesWhatItCannotDo(string $before, string $code, string $message): void
    {
        $this->useStore('redis');
        try {
            $report = $this->runCode("#[Scenario] class S { #[Process] public function run(): void { {$code} } }", before: $before);
        } catch (\TlaPhp\Php\PhpSourceError $error) {
            self::assertStringContainsString($message, $error->getMessage());

            return;
        }
        self::fail($report->toText());
    }

    public function testAPropertyThatRepeatsTheOneOfItsTraitIsFine(): void
    {
        $report = $this->runCode('#[Scenario] class S { #[Process] public function run(): void { dispatch(new Job()); } #[AtEnd] public function ran(): bool { return Model::recorded("ran") === [null]; } }',
            before: 'class Job implements \Illuminate\Contracts\Queue\ShouldQueue { use \Illuminate\Bus\Queueable; public $queue; public $middleware = []; public $tries = 3; public function handle() { Model::record("ran"); } }');
        self::assertSame('ok', $report->status, $report->toText());
    }

    public function testAJobThatSetUpSentNeedsNoProcess(): void
    {
        $job = 'class Job implements \Illuminate\Contracts\Queue\ShouldQueue { use \Illuminate\Bus\Queueable; public function handle() { Model::record("ran"); } }';
        $report = $this->runCode('#[Scenario] class S { public function setUp(): void { dispatch(new Job()); } #[AtEnd] public function ran(): bool { return Model::recorded("ran") === [null]; } }', before: $job);
        self::assertSame('ok', $report->status, $report->toText());
        $this->expectExceptionMessage('S has no #[Process] method, and setUp() put no job in the queue: nothing would run');
        $this->runCode('#[Scenario] class S { public function setUp(): void {} #[AtEnd] public function ran(): bool { return true; } }', before: $job);
    }

    /** The model of a job is read before any code of the job runs. */
    public function testAnExceptionBeforeTheJobIsShownAtTheJob(): void
    {
        $this->addFile('Note.php', '<?php namespace App; class Note extends \Illuminate\Database\Eloquent\Model { protected $guarded = []; public $timestamps = false; }');
        $this->addFile('Send.php', "<?php\nnamespace App;\n\nclass Send implements \\Illuminate\\Contracts\\Queue\\ShouldQueue\n{\n    use \\Illuminate\\Foundation\\Queue\\Queueable;\n    public function __construct(public Note \$note) {}\n    public function handle() {}\n}\n");
        $this->addFile('composer.json', '{"autoload": {"psr-4": {"App\\\\": ""}}, "require": {"laravel/framework": "^13.0"}}');
        $report = $this->runCode('#[Scenario] class S { public function setUp(): void { Model::table("notes", ["text" => "string"]); $note = Note::create(["text" => "a"]); dispatch(new Send($note)); $note->delete(); } }');
        self::assertStringContainsString('ModelNotFoundException: No query results for model [App\Note] 1 (Send.php:8)', $report->toText());
    }
}
