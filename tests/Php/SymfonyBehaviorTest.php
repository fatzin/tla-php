<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\Run\World\ScenarioReport;
use TlaPhp\Php\ScenarioRunner;

/**
 * Symfony and Doctrine: the stand-ins give the answers that the real classes gave (Symfony 8.2, ORM 3.8, DBAL 4.6, MySQL 8.4, Redis 7)
 * to the same scenarios, and what the stand-ins do not model is refused.
 */
final class SymfonyBehaviorTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../fixtures/scenarios';

    private string $directory = '';

    protected function tearDown(): void
    {
        if ($this->directory !== '') {
            self::remove($this->directory);
        }
    }

    private static function remove(string $path): void
    {
        foreach (is_dir($path) ? array_diff((array) scandir($path), ['.', '..']) : [] as $entry) {
            is_dir("{$path}/{$entry}") ? self::remove("{$path}/{$entry}") : unlink("{$path}/{$entry}");
        }
        is_dir($path) ? rmdir($path) : null;
    }

    private static function run_(string $file, string $class): ScenarioReport
    {
        foreach ((new ScenarioRunner($file, $class, [], 20_000, null))->run() as $result) {
            if ($result instanceof \Throwable) {
                throw $result;
            }
            return $result;
        }
        self::fail("There is no scenario {$class} in {$file}");
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideBehavior(): iterable
    {
        $files = [
            'symfony/behavior/UnitOfWork.php' => ['UnitOfWork'],
            'symfony/behavior/Services.php' => ['Services'],
            'symfony-wiring/behavior/Container.php' => ['Container'],
            'symfony-messenger/behavior/Messenger.php' => ['RoutedToSeveral', 'RoutedToSeveralAndHandled', 'HandlerOrder', 'HandlerChoices', 'RetryDelays', 'RetryDecision', 'Synchronously'],
        ];
        foreach ($files as $file => $classes) {
            foreach ($classes as $class) {
                yield "{$file} {$class}" => [$file, $class];
            }
        }
    }

    #[DataProvider('provideBehavior')]
    public function testHoldsAsTheRealClassesDo(string $file, string $class): void
    {
        $report = self::run_(self::FIXTURES . "/{$file}", $class);
        self::assertSame(0, $report->exitCode, $report->toText());
        self::assertNotSame([], $report->properties);
    }

    /** @param array<string, string> $files */
    private function project(array $files): void
    {
        $this->directory = sys_get_temp_dir() . '/tla-symfony-' . bin2hex(random_bytes(4));
        $files['composer.json'] = '{"autoload": {"psr-4": {"App\\\\": "src/"}}}';
        foreach ($files as $path => $text) {
            @mkdir(dirname("{$this->directory}/{$path}"), 0777, true);
            file_put_contents("{$this->directory}/{$path}", $text);
        }
    }

    /** @return iterable<string, array{array<string, string>, string}> the files, and the words of the refusal */
    public static function provideRefusals(): iterable
    {
        $scenario = static fn (string $uses, string $process) => "<?php\nnamespace App;\n{$uses}\nuse TlaPhp\\Php\\Attribute\\{Process, Scenario};\n#[Scenario]\nfinal class Check\n{\n    #[Process]\n    {$process}\n}\n";
        yield 'a version column without its type' => [[
            'src/Entity/Thing.php' => "<?php\nnamespace App\\Entity;\nuse Doctrine\\ORM\\Mapping as ORM;\n#[ORM\\Entity]\nclass Thing\n{\n    #[ORM\\Id, ORM\\GeneratedValue, ORM\\Column]\n    private ?int \$id = null;\n    #[ORM\\Version]\n    #[ORM\\Column]\n    private int \$version = 1;\n}\n",
            'scenarios/Check.php' => $scenario("use Doctrine\\ORM\\EntityManagerInterface;\nuse App\\Entity\\Thing;", 'public function run(EntityManagerInterface $em): void { $em->persist(new Thing()); $em->flush(); }'),
        ], 'the type of a #[ORM\\Version] column has to be in #[ORM\\Column(type: \'integer\')]'];
        yield 'a handler of one of several buses' => [[
            'config/packages/messenger.yaml' => "framework:\n    messenger:\n        buses:\n            command.bus: []\n            event.bus: []\n",
            'src/Message.php' => "<?php\nnamespace App;\nfinal class Message {}\n",
            'src/Handler.php' => "<?php\nnamespace App;\nuse Symfony\\Component\\Messenger\\Attribute\\AsMessageHandler;\n#[AsMessageHandler(bus: 'event.bus')]\nfinal class Handler { public function __invoke(Message \$message): void {} }\n",
            'scenarios/Check.php' => $scenario("use Symfony\\Component\\Messenger\\MessageBusInterface;", 'public function run(MessageBusInterface $bus): void { $bus->dispatch(new Message()); }'),
        ], 'which bus a dispatch goes through is not modelled when there are several'];
        yield 'a message routed to a class that does not exist' => [[
            'config/packages/messenger.yaml' => "framework:\n    messenger:\n        transports:\n            async: 'in-memory://'\n        routing:\n            'App\\Nothing': async\n",
            'src/Message.php' => "<?php\nnamespace App;\nfinal class Message {}\n",
            'scenarios/Check.php' => $scenario("use Symfony\\Component\\Messenger\\MessageBusInterface;", 'public function run(MessageBusInterface $bus): void { $bus->dispatch(new Message()); }'),
        ], 'class or interface "App\\Nothing" not found'];
        yield 'a handler with an option that is not modelled' => [[
            'src/Message.php' => "<?php\nnamespace App;\nfinal class Message {}\n",
            'src/Handler.php' => "<?php\nnamespace App;\nuse Symfony\\Component\\Messenger\\Attribute\\AsMessageHandler;\n#[AsMessageHandler(sign: true)]\nfinal class Handler { public function __invoke(Message \$message): void {} }\n",
            'scenarios/Check.php' => $scenario("use Symfony\\Component\\Messenger\\MessageBusInterface;", 'public function run(MessageBusInterface $bus): void { $bus->dispatch(new Message()); }'),
        ], 'has the option `sign`, which is not modelled'];
        yield 'transactional() of the entity manager, which ORM 3 does not have' => [[
            'src/Entity/Thing.php' => "<?php\nnamespace App\\Entity;\nuse Doctrine\\ORM\\Mapping as ORM;\n#[ORM\\Entity]\nclass Thing\n{\n    #[ORM\\Id, ORM\\GeneratedValue, ORM\\Column]\n    private ?int \$id = null;\n}\n",
            'scenarios/Check.php' => $scenario('use Doctrine\\ORM\\EntityManagerInterface;', 'public function run(EntityManagerInterface $em): void { $em->transactional(fn () => 1); }'),
        ], 'transactional() is not modelled'];
        yield 'a pattern of services.yaml that is a glob' => [[
            'config/services.yaml' => "services:\n    _defaults:\n        autoconfigure: true\n    App\\:\n        resource: '../src/*/Handler*.php'\n",
            'scenarios/Check.php' => $scenario("use Symfony\\Component\\EventDispatcher\\EventDispatcher;", 'public function run(\\Symfony\\Contracts\\EventDispatcher\\EventDispatcherInterface $events): void { $events->dispatch(new \\stdClass()); }'),
        ], 'is not modelled: name directories, or use braces'];
    }

    /** @param array<string, string> $files */
    #[DataProvider('provideRefusals')]
    public function testRefusesWhatItDoesNotModel(array $files, string $words): void
    {
        $this->project($files);
        try {
            $report = self::run_("{$this->directory}/scenarios/Check.php", 'Check');
        } catch (\Throwable $refusal) {
            self::assertStringContainsString($words, $refusal->getMessage());
            return;
        }
        self::fail("It was not refused: {$report->toText()}");
    }
}
