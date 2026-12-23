<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\PhpSourceError;

/** What Laminas and Slim do that the stand-ins leave out is refused, at the line of the application. */
final class LaminasSlimLimitsTest extends TestCase
{
    use RunsScenarioCode;

    private const SLIM = '$app = \Slim\Factory\AppFactory::create(); $app->get("/x", fn () => throw new \RuntimeException("x")); $send = fn (string $accept) => $app->handle((new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest("GET", "/x")->withHeader("Accept", $accept));';

    /** @return iterable<string, array{string, string}> a statement and what the refusal says */
    public static function provideRefusals(): iterable
    {
        yield 'delegators of the service manager' => ['new \Laminas\ServiceManager\ServiceManager(["delegators" => []]);', 'delegators'];
        yield 'the event manager of Laminas' => ['new \Laminas\EventManager\EventManager();', 'Laminas\EventManager\EventManager was not found'];
        yield 'an XML error page of Slim' => [self::SLIM . ' $app->addErrorMiddleware(false, false, false); $send("application/xml");', 'XML error pages are not modelled'];
        yield 'the details of an error of Slim' => [self::SLIM . ' $app->addErrorMiddleware(true, false, false); $send("text/html");', 'The details of an error (file, line, trace) are not modelled'];
        yield 'a URL made by the route parser of Slim' => ['(new \Slim\Routing\RouteParser())->urlFor("x");', 'urlFor() is not modelled'];
    }

    #[DataProvider('provideRefusals')]
    public function testRefuses(string $statement, string $message): void
    {
        $this->expectException(PhpSourceError::class);
        $this->expectExceptionMessage($message);
        $this->runCode("#[Scenario] class S { public function setUp(): void { Model::table(\"n\", [\"v\" => \"int\"]); } #[Process] public function p() {\n{$statement}\n} }");
    }

    /** Real Laminas (lam_41): the columns of the table (id and two more), rows or none. */
    public function testAResultWithoutRowsKnowsItsColumns(): void
    {
        $report = $this->runCode('#[Scenario] class S {
            public function setUp(): void { Model::table("n", ["v" => "int", "w" => "int"]); }
            #[Process] public function p(\Laminas\Db\Adapter\Adapter $adapter): void
            {
                $people = new \Laminas\Db\TableGateway\TableGateway("n", $adapter);
                Model::record("columns", [$people->select()->getFieldCount(), $people->select(["v" => 99])->getFieldCount()]);
            }
            #[AtEnd] public function ok(): bool { return Model::recorded("columns") === [[3, 3]]; }
        }');
        self::assertSame('ok', $report->status, $report->toText());
    }

    public function testAResultOfPdoIsReadOnce(): void
    {
        $report = $this->runCode('#[Scenario] class S {
            public function setUp(): void { Model::table("n", ["v" => "int"]); Model::insert("n", ["v" => 1]); Model::insert("n", ["v" => 2]); }
            #[Process] public function p(\Laminas\Db\Adapter\Adapter $adapter): void
            {
                $none = (new \Laminas\Db\TableGateway\TableGateway("n", $adapter))->select(["v" => 9]);
                foreach ($none as $row) {}
                foreach ($none as $row) {}
                $rows = $adapter->createStatement("SELECT v FROM n")->execute();
                $seen = [];
                foreach ($rows as $row) { $seen[] = $row["v"]; }
                try { foreach ($rows as $row) {} } catch (\Laminas\Db\Adapter\Exception\RuntimeException $error) { $seen[] = "again"; }
                Model::record("seen", $seen);
            }
            #[AtEnd] public function ok(): bool { return Model::recorded("seen") === [[1, 2, "again"]]; }
        }');
        self::assertSame('ok', $report->status, $report->toText());
    }

    public function testTheErrorHandlerOfSlimNamesTheMethodsAndAnswersOptions(): void
    {
        $report = $this->runCode('#[Scenario] class S {
            #[Process] public function p(): void
            {
                $app = \Slim\Factory\AppFactory::create();
                $app->map(["PUT", "PATCH"], "/x", fn ($request, $response) => $response);
                $app->addErrorMiddleware(false, false, false);
                $send = fn (string $method) => $app->handle((new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest($method, "/x"));
                Model::record("answers", [$send("GET")->getStatusCode(), $send("GET")->getHeaderLine("Allow"), $send("OPTIONS")->getStatusCode(), $send("PUT")->getStatusCode()]);
            }
            #[AtEnd] public function ok(): bool { return Model::recorded("answers") === [[405, "PUT, PATCH", 200, 200]]; }
        }');
        self::assertSame('ok', $report->status, $report->toText());
    }
}
