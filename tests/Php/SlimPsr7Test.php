<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\PhpSourceError;

/** The messages of PSR-7, as slim/psr7 has them, are shared by Slim and by Yii 3's data responses. */
final class SlimPsr7Test extends TestCase
{
    use RunsScenarioCode;

    /** @return iterable<string, array{string, string}> */
    public static function provideRefusals(): iterable
    {
        yield 'the resource of a stream' => ['(new \Slim\Psr7\Factory\StreamFactory())->createStream("a")->detach();', 'detach() hands out a PHP resource'];
        yield 'the metadata of a stream' => ['(new \Slim\Psr7\Factory\StreamFactory())->createStream("a")->getMetadata();', 'getMetadata() describes a PHP resource'];
        yield 'a stream of a file' => ['(new \Slim\Psr7\Factory\StreamFactory())->createStreamFromFile("/tmp/a");', 'A stream of a file is not modelled'];
    }

    #[DataProvider('provideRefusals')]
    public function testRefuses(string $statement, string $message): void
    {
        $this->expectException(PhpSourceError::class);
        $this->expectExceptionMessage($message);
        $this->runCode("#[Scenario] class S { #[Process] public function p() {\n{$statement}\n} }");
    }

    public function testADataResponseOfYii3IsAResponse(): void
    {
        $report = $this->runCode('#[Scenario] class S {
            #[Process] public function p(\Yiisoft\DataResponse\DataResponseFactoryInterface $factory): void
            {
                $response = $factory->createResponse(["a" => 1], 201)->withHeader("X-A", ["a", "b"]);
                $response->getBody()->write("text");
                Model::record("answer", [$response->getData(), $response->getStatusCode(), $response->getReasonPhrase(), $response->getHeaderLine("x-a"), (string) $response->getBody()]);
            }
            #[AtEnd] public function ok(): bool { return Model::recorded("answer") === [[["a" => 1], 201, "Created", "a,b", "text"]]; }
        }');
        self::assertSame('ok', $report->status, $report->toText());
    }

    public function testAHandlerGetsTheFactoriesOfPsr17(): void
    {
        $report = $this->runCode('#[Scenario] class S {
            #[Process] public function p(\Psr\Http\Message\ResponseFactoryInterface $responses, \Psr\Http\Message\StreamFactoryInterface $streams, \Psr\Http\Message\UriFactoryInterface $uris, \Psr\Http\Message\ServerRequestFactoryInterface $requests): void
            {
                Model::record("made", [$responses->createResponse(404)->getReasonPhrase(), (string) $streams->createStream("x"), (string) $uris->createUri("/a b?c=d"), $requests->createServerRequest("PUT", "/x")->getMethod()]);
            }
            #[AtEnd] public function ok(): bool { return Model::recorded("made") === [["Not Found", "x", "/a%20b?c=d", "PUT"]]; }
        }');
        self::assertSame('ok', $report->status, $report->toText());
    }
}
