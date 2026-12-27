<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Calls to other systems that fail: before these did their work, or after it, when only the answer got lost. */
final class FailuresTest extends TestCase
{
    use RunsScenarioCode;

    private const string PAY = 'class Timeout extends \RuntimeException {} function charge(): void { Model::call("charge 30", fn () => Model::record("charges", 30), new Timeout()); }';

    public function testAnAnswerThatGotLostIsNoWorkThatWasNotDone(): void
    {
        $scenario = '#[Scenario] class S { #[Process] public function pay() { try { charge(); } catch (Timeout) { charge(); } } #[AtEnd] public function once(): bool { return count(Model::recorded("charges")) === 1; } }';
        $report = $this->runCode($scenario, before: self::PAY);
        self::assertSame(0, $report->exitCode);
        self::assertStringContainsString('No call to another system fails (--failures 1 tries that).', $report->toText());
        $report = $this->runCode($scenario, ['failures' => 1], self::PAY);
        self::assertSame(12, $report->exitCode);
        $text = $report->toText();
        self::assertStringContainsString("1. pay: charge 30 -> fails: it gets there and is done, and the answer is lost\n", $text);
        self::assertStringContainsString("2. pay: charge 30 -> ends\n", $text);
        self::assertStringContainsString('One call to another system may fail, before or after it did its work.', $text);
    }

    /** With one failure the second try goes well, and with two it may not. */
    public function testCountsTheFailures(): void
    {
        $scenario = '#[Scenario(failures: %d)] class S { #[Process] public function pay() { try { charge(); } catch (Timeout) { charge(); } } #[AtEnd] public function paid(): bool { return Model::recorded("charges") !== []; } }';
        self::assertSame(0, $this->runCode(sprintf($scenario, 1), before: self::PAY)->exitCode);
        $report = $this->runCode(sprintf($scenario, 2), before: self::PAY);
        self::assertSame(12, $report->exitCode);
        self::assertSame(2, substr_count($report->toText(), '-> fails: it never gets there'));
    }

    public function testGivesWhatTheOtherSystemAnswers(): void
    {
        $report = $this->runCode('#[Scenario] class S { #[Process] public function ask() { Model::record("said", Model::call("ask", fn () => 42, new \RuntimeException())); } #[AtEnd] public function ok(): bool { return Model::recorded("said") === [42]; } }');
        self::assertSame(0, $report->exitCode);
    }

    public function testSaysWhenNobodyCalledAnotherSystem(): void
    {
        $scenario = '#[Scenario] class S { #[Process] public function p() { Model::record("a"); } }';
        self::assertStringContainsString('Nobody called another system, so no failure of one was tried.', $this->runCode($scenario, ['failures' => 1])->toText());
        self::assertStringNotContainsString('another system', $this->runCode($scenario)->toText());
    }

    /** @return iterable<string, array{string, string, string, string}> what is set up, what is done, the exception that says that it failed, and what is recorded */
    public static function provideCalls(): iterable
    {
        yield 'Http of Laravel' => ['\Illuminate\Support\Facades\Http::fake(["*" => function () { Model::record("done"); return \Illuminate\Support\Facades\Http::response([]); }]);', '\Illuminate\Support\Facades\Http::post("https://pay.test/charge", ["a" => 1]);', '\Illuminate\Http\Client\ConnectionException', ''];
        yield 'mail of Laravel' => ['', '\Illuminate\Support\Facades\Mail::to("a@example.com")->send(new Hello());', '\Symfony\Component\Mailer\Exception\TransportExceptionInterface', 'class Hello extends \Illuminate\Mail\Mailable { public function build() { return $this; } }'];
        yield 'a queue of Laravel' => ['config(["queue.default" => "redis", "queue.connections.redis.driver" => "redis"]);', '\Illuminate\Support\Facades\Bus::dispatch(new Job());', '\RedisException', 'class Job implements \Illuminate\Contracts\Queue\ShouldQueue { use \Illuminate\Bus\Queueable; public function handle(): void { Model::record("done"); } }'];
        yield 'the client of Symfony' => ['', '(new \Symfony\Component\HttpClient\MockHttpClient(function () { Model::record("done"); return new \Symfony\Component\HttpClient\Response\MockResponse("{}"); }))->request("POST", "https://pay.test/charge");', '\Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface', ''];
        yield 'mail() of PHP' => ['', 'mail("a@example.com", "Hi", "text") || throw new \UnexpectedValueException();', '\UnexpectedValueException', ''];
    }

    #[DataProvider('provideCalls')]
    public function testWhatIsKnownOfTheFrameworksCanFail(string $boot, string $call, string $exception, string $before): void
    {
        $scenario = "#[Scenario] class S { public function boot(): void { {$boot} } #[Process] public function p(): void { try { {$call} Model::record('well'); } catch ({$exception}) { Model::record('failed'); } } #[AtEnd] public function ok(): bool { return %s; } }";
        $done = '[...Model::recorded("done"), ...Model::recorded("mail")]';
        self::assertSame(0, $this->runCode(sprintf($scenario, "count({$done}) === 1 && count(Model::recorded('well')) === 1"), before: $before)->exitCode);
        // Nothing but these two is known, whatever happens.
        self::assertSame(0, $this->runCode(sprintf($scenario, "count({$done}) <= 1 && count(Model::recorded('well')) + count(Model::recorded('failed')) === 1"), ['failures' => 1], $before)->exitCode);
        self::assertSame(12, $this->runCode(sprintf($scenario, "{$done} !== []"), ['failures' => 1], $before)->exitCode);
        // mail() only gives it to a program of this computer, which says so when it took it.
        self::assertSame(str_starts_with($call, 'mail(') ? 0 : 12, $this->runCode(sprintf($scenario, "{$done} === [] || Model::recorded('failed') === []"), ['failures' => 1], $before)->exitCode);
    }

    /** A row of the database is there with the transaction, or it is not: there is no answer to lose. */
    public function testAQueueInTheDatabaseIsNoOtherSystem(): void
    {
        $job = 'class Job implements \Illuminate\Contracts\Queue\ShouldQueue { use \Illuminate\Bus\Queueable; public function handle(): void { Model::record("done"); } }';
        $report = $this->runCode('#[Scenario] class S { public function boot(): void { config(["queue.default" => "database", "queue.connections.database.driver" => "database"]); } #[Process] public function p() { \Illuminate\Support\Facades\Bus::dispatch(new Job()); } #[AtEnd] public function ok(): bool { return count(Model::recorded("done")) === 1; } }', ['failures' => 1], $job);
        self::assertSame(0, $report->exitCode, $report->toText());
    }
}
