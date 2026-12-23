<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\PhpSourceError;

/** What an application of some size has besides its services: decorators, voters, listeners, and tables with many columns. */
final class ApplicationTest extends TestCase
{
    use RunsScenarioCode;

    private const string SERVICES = "services:\n    _defaults: { autowire: true, autoconfigure: true }\n    App\\:\n        resource: '../src/'\n";

    private function symfony(string ...$files): void
    {
        $this->addFile('composer.json', '{"autoload": {"psr-4": {"App\\\\": "src/"}}, "require": {"symfony/framework-bundle": "^8.0", "doctrine/orm": "^3.0"}}');
        $this->addFile('config/services.yaml', self::SERVICES);
        foreach ($files as $path => $code) {
            $this->addFile($path, str_ends_with($path, '.php') ? "<?php\nnamespace App;\n{$code}\n" : $code);
        }
    }

    public function testDecoratesServices(): void
    {
        $decorator = static fn (string $name, int $priority): string => "use Symfony\\Component\\DependencyInjection\\Attribute\\{AsDecorator, AutowireDecorated};\n#[AsDecorator(Rates::class, priority: {$priority})] final class {$name} implements Rates { public function __construct(#[AutowireDecorated] private Rates \$inner) {} public function of(string \$code): string { return '{$name}(' . \$this->inner->of(\$code) . ')'; } }";
        $this->symfony(...[
            'src/Rates.php' => 'interface Rates { public function of(string $code): string; }',
            'src/BankRates.php' => "use Symfony\\Component\\DependencyInjection\\Attribute\\AsAlias;\n#[AsAlias(Rates::class)] final class BankRates implements Rates { public function of(string \$code): string { return \$code; } }",
            'src/Cached.php' => $decorator('Cached', 5),
            'src/Logged.php' => $decorator('Logged', 1),
            'src/Shop.php' => "use Symfony\\Contracts\\Service\\Attribute\\Required;\nfinal class Shop { private Rates \$rates; #[Required] public function setRates(Rates \$rates): void { \$this->rates = \$rates; } public function ask(): string { return \$this->rates->of('USD'); } }",
        ]);
        // The highest priority is the closest to the service.
        $report = $this->runCode('#[Scenario] class S { #[Process] public function p(Shop $shop): void { Model::record("said", $shop->ask()); } #[AtEnd] public function ok(): bool { return Model::recorded("said") === ["Logged(Cached(USD))"]; } }');
        self::assertSame('ok', $report->status, $report->toText());
    }

    private const string USER = 'use Symfony\Component\Security\Core\User\UserInterface; final class User implements UserInterface { public function __construct(public string $name, private array $roles = []) {} public function getRoles(): array { return [...$this->roles, "ROLE_USER"]; } public function eraseCredentials(): void {} public function getUserIdentifier(): string { return $this->name; } }';

    public function testAsksVotersAndRoles(): void
    {
        $this->symfony(...[
            'config/packages/security.yaml' => "security:\n    role_hierarchy:\n        ROLE_ADMIN: ROLE_EDITOR\n        ROLE_EDITOR: [ROLE_WRITER, ROLE_READER]\n",
            'src/User.php' => self::USER,
            'src/Post.php' => 'final class Post { public function __construct(public string $author) {} }',
            'src/PostVoter.php' => 'use Symfony\Component\Security\Core\Authorization\Voter\{Vote, Voter}; use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
                final class PostVoter extends Voter { protected function supports(string $attribute, mixed $subject): bool { return $attribute === "EDIT" && $subject instanceof Post; } protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool { return $token->getUser() instanceof User && $token->getUser()->name === $subject->author; } }',
        ]);
        $report = $this->runCode('use Symfony\Bundle\SecurityBundle\Security;
            #[Scenario] class S {
                #[Process] public function p(Security $security): void {
                    $ask = fn () => Model::record("said", array_map(fn ($what) => (int) $security->isGranted(...$what), [["PUBLIC_ACCESS"], ["IS_AUTHENTICATED_FULLY"], ["ROLE_USER"], ["ROLE_READER"], ["ROLE_ADMIN"], ["EDIT", new Post("ana")], ["EDIT", new Post("bia")], ["DELETE", new Post("ana")]]));
                    $ask();
                    $security->login(new User("ana"));
                    $ask();
                    $security->login(new User("bia", ["ROLE_ADMIN"]));
                    $ask();
                }
                #[AtEnd] public function ok(): bool { return Model::recorded("said") === [[1, 0, 0, 0, 0, 0, 0, 0], [1, 1, 1, 0, 0, 1, 0, 0], [1, 1, 1, 1, 1, 0, 1, 0]]; }
            }');
        self::assertSame('ok', $report->status, $report->toText());
    }

    public function testRunsCommands(): void
    {
        $this->symfony(...[
            'src/Old.php' => 'use Symfony\Component\Console\Command\Command; use Symfony\Component\Console\Input\{InputArgument, InputInterface, InputOption}; use Symfony\Component\Console\Output\OutputInterface; use Symfony\Component\Console\Style\SymfonyStyle; use TlaPhp\Php\Model;
                #[\Symfony\Component\Console\Attribute\AsCommand("app:old")] final class Old extends Command {
                    public function __construct(private Clock $clock) { parent::__construct(); }
                    protected function configure(): void { $this->setDescription("x")->addArgument("day", InputArgument::OPTIONAL, "", "today")->addArgument("shop", InputArgument::REQUIRED)->addOption("limit", "l", InputOption::VALUE_REQUIRED, "", 100)->addOption("dry-run", null, InputOption::VALUE_NONE); }
                    protected function execute(InputInterface $input, OutputInterface $output): int { $io = new SymfonyStyle($input, $output); $io->section("x"); foreach ($io->progressIterate([1]) as $_) { Model::record("said", [$this->clock->now(), $input->getArgument("day"), $input->getOption("limit"), $input->getOption("dry-run"), $io->confirm("Sure?", false)]); } $io->success(["Done"]); return Command::SUCCESS; }
                }',
            'src/Clock.php' => 'final class Clock { public function now(): string { return "noon"; } }',
            'src/Fresh.php' => 'use Symfony\Component\Console\Attribute\{Argument, AsCommand, Option}; use Symfony\Component\Console\Style\SymfonyStyle; use TlaPhp\Php\Model;
                #[AsCommand("app:fresh")] final class Fresh extends \Symfony\Component\Console\Command\Command { public function __invoke(SymfonyStyle $io, #[Argument] int $shopId, #[Argument] ?string $day, #[Option] bool $isDry = false, #[Option] int $limit = 5): int { Model::record("said", [$shopId, $day, $isDry, $limit]); return 1; } }',
        ]);
        $report = $this->runCode('use Symfony\Component\Console\Input\ArrayInput; use Symfony\Component\Console\Output\NullOutput;
            #[Scenario] class S {
                #[Process] public function p(Old $old, Fresh $fresh): void {
                    $run = function ($command, array $given) { try { Model::record("said", $command->run(new ArrayInput($given), new NullOutput())); } catch (\Exception $error) { Model::record("said", $error->getMessage()); } };
                    $run($old, ["shop" => 1, "--dry-run" => true]);
                    $run($old, ["shop" => 1, "-l" => "5", "day" => "x"]);
                    $run($old, []);
                    $run($old, ["shop" => 1, "--dry" => true]);
                    $run($fresh, ["shop-id" => "3"]);
                    $run($fresh, ["shop-id" => 3, "day" => "x", "--is-dry" => true, "--limit" => "7"]);
                }
                #[AtEnd] public function ok(): bool { return Model::recorded("said") === [["noon", "today", 100, true, false], 0, ["noon", "x", "5", false, false], 0, "Not enough arguments (missing: \"shop\").", "The \"--dry\" option does not exist.", [3, null, false, 5], 1, [3, "x", true, 7], 1]; }
            }');
        self::assertSame('ok', $report->status, $report->toText());
    }

    private const string ENTITIES = 'use Doctrine\ORM\Mapping as ORM;
        enum Kind: string { case Plain = "plain"; case Gold = "gold"; }
        #[ORM\Entity] class Country { #[ORM\Id, ORM\GeneratedValue, ORM\Column] public ?int $id = null; #[ORM\Column(length: 2, unique: true)] public string $code; }
        #[ORM\Entity] class Customer { #[ORM\Id, ORM\GeneratedValue, ORM\Column] public ?int $id = null; #[ORM\Column(unique: true)] public string $email; #[ORM\Column] public Kind $kind; #[ORM\Column] public int $balance = 7; #[ORM\Column] public \DateTimeImmutable $since; #[ORM\Column] public array $tags = ["new"]; #[ORM\Column(options: ["default" => "CURRENT_TIMESTAMP"])] public \DateTimeImmutable $seen; #[ORM\Column(nullable: true)] public ?string $note = null; #[ORM\ManyToOne, ORM\JoinColumn(nullable: false)] public Country $country; }';

    /** @return iterable<string, array{string}> */
    public static function provideDatabases(): iterable
    {
        yield 'MySQL' => ['mysql'];
        yield 'PostgreSQL' => ['postgres'];
    }

    #[DataProvider('provideDatabases')]
    public function testFillsInTheRowsOfEntities(string $database): void
    {
        $report = $this->runCode('use TlaPhp\Php\Rows; use Doctrine\ORM\EntityManagerInterface;
            #[Scenario] class S {
                private array $ids;
                public function setUp(): void { $this->ids = [Rows::add(Customer::class), Rows::add(Customer::class, ["kind" => Kind::Gold, "balance" => 1]), ...Rows::addMany(2, Customer::class, ["country" => Rows::add(Country::class, ["code" => "BR"])])]; }
                #[Process] public function p(EntityManagerInterface $em): void {
                    foreach ($this->ids as $id) { $one = $em->find(Customer::class, $id); Model::record("rows", [$one->id, $one->email, $one->kind->name, $one->balance, $one->tags, $one->note, $one->country->code, $one->since == $one->seen]); }
                    $new = new Customer(); $new->email = "x"; $new->kind = Kind::Plain; $new->since = $new->seen = new \DateTimeImmutable(); $new->country = $one->country; $em->persist($new); $em->flush();
                    Model::record("rows", $new->id);
                }
                #[AtEnd] public function ok(): bool { return Model::recorded("rows") === [[1, "email1", "Plain", 7, ["new"], null, "1", true], [2, "email2", "Gold", 1, ["new"], null, "1", true], [3, "email3", "Plain", 7, ["new"], null, "BR", true], [4, "email4", "Plain", 7, ["new"], null, "BR", true], 5]; }
            }', ['database' => $database], self::ENTITIES);
        self::assertSame('ok', $report->status, $report->toText());
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideMistakes(): iterable
    {
        yield 'a table' => ['Rows::add("customer_");', 'Rows::add() found no table customer_'];
        yield 'a property' => ['Rows::add(Customer::class, ["mail" => "a"]);', 'Rows::add() got mail, which is no property with a column, nor a column, of App\Customer'];
    }

    #[DataProvider('provideMistakes')]
    public function testSaysWhatIsWrongWithARow(string $code, string $message): void
    {
        $this->expectException(PhpSourceError::class);
        $this->expectExceptionMessage($message);
        $this->runCode("use TlaPhp\\Php\\Rows; #[Scenario] class S { public function setUp(): void { {$code} } #[Process] public function p(): void {} }", before: self::ENTITIES);
    }

    public function testFillsInTheRowsOfModels(): void
    {
        $this->addFile('composer.json', '{"require": {"laravel/framework": "^13.0"}}');
        $this->addFile('database/migrations/2026_01_01_000000_create.php', '<?php use Illuminate\Database\Migrations\Migration; use Illuminate\Database\Schema\Blueprint; use Illuminate\Support\Facades\Schema;
            return new class extends Migration { public function up(): void {
                Schema::create("users", function (Blueprint $table) { $table->id(); $table->string("name"); $table->string("email")->unique(); });
                Schema::create("orders", function (Blueprint $table) { $table->id(); $table->foreignId("user_id")->constrained(); $table->enum("status", ["open", "paid"]); $table->decimal("total", 8, 2); $table->json("items"); $table->timestamps(); });
            } };');
        $report = $this->runCode('use TlaPhp\Php\Rows; use Illuminate\Support\Facades\DB;
            class Order extends \Illuminate\Database\Eloquent\Model { protected static function booted(): void { static::creating(fn () => throw new \Error("An event ran")); } }
            #[Scenario] class S {
                public function setUp(): void { Rows::add(Order::class, ["total" => "9.90"]); Rows::add("orders", ["status" => "paid"]); }
                #[Process] public function p(): void { foreach (DB::table("orders")->orderBy("id")->get() as $one) { Model::record("rows", [$one->user_id, $one->status, $one->total, $one->items, $one->created_at]); } Model::record("rows", DB::table("users")->value("email")); }
                #[AtEnd] public function ok(): bool { return Model::recorded("rows") === [[1, "open", "9.90", "[]", null], [1, "paid", "0.00", "[]", null], "email1"]; }
            }');
        self::assertSame('ok', $report->status, $report->toText());
    }

    /** Containers build services without strict types, .env is the environment, and a channel of Monolog is a logger. */
    public function testBuildsServicesFromTheEnvironment(): void
    {
        $this->symfony(...[
            '.env' => "MAIL_ENABLED=1\nMAIL_LIMIT=20\nMAIL_KEY='abc'\n",
            'data/rates.json' => '{"USD": 5}',
            'src/Mail.php' => 'use Symfony\Component\DependencyInjection\Attribute\{Autowire, Target}; use Psr\Log\LoggerInterface;
                final class Mail { public function __construct(#[Autowire("%env(MAIL_ENABLED)%")] public readonly bool $on, #[Autowire("%env(MAIL_LIMIT)%")] public readonly int $limit, #[Target("mailLogger")] private LoggerInterface $logger) {}
                    public function read(): array { $this->logger->info("reads"); return [$this->on, $this->limit, $_ENV["MAIL_KEY"], getenv("MAIL_KEY"), getenv("NOTHING"), $_SERVER["NOTHING"] ?? "no", json_decode(file_get_contents(__DIR__ . "/../data/rates.json"), true), is_file(__DIR__ . "/none")]; } }',
        ]);
        $report = $this->runCode('#[Scenario] class S { #[Process] public function p(Mail $mail): void { Model::record("read", $mail->read()); } #[AtEnd] public function ok(): bool { return Model::recorded("read") === [[true, 20, "abc", "abc", false, "no", ["USD" => 5], false]]; } }');
        self::assertSame('ok', $report->status, $report->toText());
        self::assertStringContainsString('what .env says', $report->toText());
    }

    public function testReadsNoFileOutsideOfTheProject(): void
    {
        $this->symfony(...['.env' => 'KEY=1']);
        foreach (['__DIR__ . "/.env"', '"/etc/hostname"', '__DIR__ . "/../x"'] as $path) {
            try {
                $this->runCode('#[Scenario] class S { #[Process] public function p(): void { file_get_contents(' . $path . '); } }');
                self::fail("{$path} was read");
            } catch (PhpSourceError $error) {
                self::assertStringContainsString('for the files of the project only', $error->getMessage());
            }
        }
    }

    public function testReadsTheProcessorsOfTheEnvironment(): void
    {
        $this->symfony(...[
            '.env' => "HOSTS=\"a,b\"\nEMPTY=\nSETTINGS={\"limit\":7}\n",
            'config/services.yaml' => "parameters:\n    fallback: 5\n" . self::SERVICES,
            'src/Settings.php' => 'use Symfony\Component\DependencyInjection\Attribute\Autowire;
                final class Settings { public function __construct(#[Autowire("%env(csv:HOSTS)%")] public array $hosts, #[Autowire("%env(csv:EMPTY)%")] public array $none, #[Autowire("%env(int:default:fallback:NOBODY)%")] public int $size, #[Autowire("%env(key:limit:json:SETTINGS)%")] public int $limit, #[Autowire("%env(default::NOBODY)%")] public ?string $missing) {} }',
        ]);
        $report = $this->runCode('#[Scenario] class S { #[Process] public function p(Settings $s): void { Model::record("read", [$s->hosts, $s->none, $s->size, $s->limit, $s->missing]); } #[AtEnd] public function ok(): bool { return Model::recorded("read") === [[["a", "b"], [], 5, 7, null]]; } }');
        self::assertSame('ok', $report->status, $report->toText());
    }

    public function testNeedsThePackageOfTheRateLimiter(): void
    {
        $this->symfony(...[
            'config/packages/rate_limiter.yaml' => "framework:\n    rate_limiter:\n        sign_in: { policy: fixed_window, limit: 1, interval: '1 minute' }\n",
            'src/SignIn.php' => 'use Symfony\Component\DependencyInjection\Attribute\Target; use Symfony\Component\RateLimiter\RateLimiterFactory;
                final class SignIn { public function __construct(#[Target("signInLimiter")] private RateLimiterFactory $limiter) {} public function run(): void {} }',
        ]);
        $this->expectException(PhpSourceError::class);
        $this->expectExceptionMessage('The rate limiter sign_in needs vendor/symfony/rate-limiter');
        $this->runCode('#[Scenario] class S { #[Process] public function p(SignIn $s): void { $s->run(); } }');
    }

    public function testControllersAskWhoMayAndValidateNothing(): void
    {
        $this->symfony(...[
            'src/User.php' => self::USER,
            'src/Posts.php' => 'use Symfony\Bundle\FrameworkBundle\Controller\AbstractController; use Symfony\Component\Validator\Validator\ValidatorInterface;
                final class Posts extends AbstractController { public function save(ValidatorInterface $validator): int { $this->denyAccessUnlessGranted("ROLE_USER"); return count($validator->validate(new \stdClass())); } }',
        ]);
        $code = static fn (string $before): string => 'use Symfony\Bundle\SecurityBundle\Security; #[Scenario] class S { #[Process] public function p(Security $security, Posts $posts, \Symfony\Component\Validator\Validator\ValidatorInterface $v): void { ' . $before . ' Model::record("errors", $posts->save($v)); } #[AtEnd] public function ok(): bool { return Model::recorded("errors") === [0]; } }';
        $report = $this->runCode($code('$security->login(new User("ana"));'));
        self::assertSame('ok', $report->status, $report->toText());
        self::assertStringContainsString('finds nothing wrong', $report->toText());
        self::assertStringContainsString('AccessDeniedException', $this->runCode($code(''))->toText());
    }

    /** As serialize() does: an object that is there twice comes back once, and __serialize() and __sleep() are asked. */
    public function testKeepsWhatIsInAMessageTogether(): void
    {
        $this->symfony(...[
            'config/packages/messenger.yaml' => "framework:\n    messenger:\n        transports: { later: 'redis://x' }\n        routing: { 'App\\Paid': later }\n",
            'src/Paid.php' => 'final class Node { public ?Node $other = null; } final class Secret { public string $a = "a"; public string $b = "b"; public function __serialize(): array { return ["a" => $this->a]; } public function __unserialize(array $data): void { $this->a = $data["a"]; $this->b = "gone"; } }
                final class Slept { public int $x = 1; public int $y = 2; public function __sleep(): array { return ["x"]; } public function __wakeup(): void { $this->y = 9; } }
                final class Paid { public function __construct(public Node $first, public Node $second, public Secret $secret, public Slept $slept) {} }',
            'src/PaidHandler.php' => 'use Symfony\Component\Messenger\Attribute\AsMessageHandler; use TlaPhp\Php\Model;
                #[AsMessageHandler] final class PaidHandler { public function __invoke(Paid $m): void { Model::record("got", [$m->first === $m->second, $m->first->other === $m->first, $m->secret->a, $m->secret->b, $m->slept->x, $m->slept->y]); } }',
        ]);
        $report = $this->runCode('use Symfony\Component\Messenger\MessageBusInterface; #[Scenario] class S { #[Process] public function p(MessageBusInterface $bus): void { $n = new Node(); $n->other = $n; $bus->dispatch(new Paid($n, $n, new Secret(), new Slept())); } #[AtEnd] public function ok(): bool { return Model::recorded("got") === [[true, true, "a", "gone", 1, 9]]; } }');
        self::assertSame('ok', $report->status, $report->toText());
    }

    /** A row of fifty columns would hide the one that matters. */
    public function testReportsOfWideTablesShowWhatHasAValue(): void
    {
        $columns = implode(', ', array_map(static fn (int $i): string => "'c{$i}' => '?integer'", range(1, 9)));
        $report = $this->runCode('#[Scenario] class S {
            public function setUp(): void { Model::table("wide", ["id" => "integer", "stock" => "integer", ' . $columns . ']); }
            #[Process] public function p(\PDO $pdo): void { $pdo->prepare("INSERT INTO wide (stock, c1, c2, c3, c4, c5, c6, c7, c8, c9) VALUES (0, NULL, 7, NULL, NULL, NULL, NULL, NULL, NULL, NULL)")->execute(); $pdo->query("SELECT id, stock, c1, c2, c3, c4, c5, c6, c7 FROM wide"); }
            #[AtEnd] public function no(): bool { return false; }
        }');
        $text = $report->toText();
        self::assertStringContainsString('insert into wide (stock, c2) values (0, 7) -> id 1', $text);
        self::assertStringContainsString('wide: + id 1, stock 0, c2 7 ...', $text);
        self::assertStringContainsString('select id, stock, c1, ... 6 more from wide -> id 1, stock 0, c2 7 ...', $text);
    }

    public function testAFakeMayExtendAFinalClass(): void
    {
        $this->symfony(...[
            'src/Mailer.php' => 'final class Mailer { public function __construct(private \Aws\Client $client) {} public function send(): bool { return $this->client->send(); } }',
            'src/Shop.php' => 'final class Shop { public function __construct(private Mailer $mailer) {} public function ask(): bool { return $this->mailer->send(); } }',
        ]);
        $report = $this->runCode('
            final class NoMail extends Mailer { public function __construct() {} public function send(): bool { return true; } }
            #[Scenario] #[Bind(Mailer::class, NoMail::class)] class S { #[Process] public function p(Shop $shop): void { Model::record("said", $shop->ask()); } #[AtEnd] public function ok(): bool { return Model::recorded("said") === [true]; } }');
        self::assertSame('ok', $report->status, $report->toText());
    }

    /** The answers are those of Laravel 13.48. */
    public function testAFakeOfHttpSeesTheWholeRequest(): void
    {
        $report = $this->runCode('use Illuminate\Support\Facades\Http;
            #[Scenario] class S {
                public function boot(): void { Http::fake(["pay.example.com/*" => function ($r) {
                    Model::record("said", [$r->method(), $r->url(), $r["amount"], $r->header("Idempotency-Key"), $r->hasHeader("Authorization", "Bearer t"), $r->isJson(), $r->isForm(), $r->body(), isset($r["x"])]);
                    return Http::response(["id" => 1], 201);
                }]); }
                #[Process] public function p(): void {
                    Http::withToken("t")->withHeaders(["Idempotency-Key" => "order-1"])->post("https://pay.example.com/c", ["amount" => 5]);
                    Http::baseUrl("https://pay.example.com")->asForm()->post("/c", ["amount" => 6]);
                    Http::acceptJson()->get("https://pay.example.com/c", ["amount" => 7, "q" => "a b"]);
                }
                #[AtEnd] public function ok(): bool { return Model::recorded("said") === [
                    ["POST", "https://pay.example.com/c", 5, ["order-1"], true, true, false, "{\"amount\":5}", false],
                    ["POST", "https://pay.example.com/c", 6, [], false, false, true, "amount=6", false],
                    ["GET", "https://pay.example.com/c?amount=7&q=a%20b", 7, [], false, false, false, "", false],
                ]; }
            }');
        self::assertSame('ok', $report->status, $report->toText());
    }

    public function testUploadsAreNamesThatOthersCanSee(): void
    {
        $this->symfony(...[
            'src/PhotoController.php' => 'use Symfony\Component\HttpFoundation\{JsonResponse, Request}; use Symfony\Component\HttpFoundation\File\UploadedFile;
                final class PhotoController { public function upload(Request $request): JsonResponse {
                    $file = $request->files->get("photo");
                    if (!$file instanceof UploadedFile || !$file->isValid()) { return new JsonResponse(["error" => "No file"], 400); }
                    $moved = $file->move("/var/photos", "1." . $file->guessExtension());
                    return new JsonResponse([$file->getClientOriginalName(), $file->getClientMimeType(), $moved->getPathname(), count($request->files->all("more"))]);
                } }',
        ]);
        $report = $this->runCode('use Symfony\Component\HttpFoundation\Request; use Symfony\Component\HttpFoundation\File\UploadedFile;
            #[Scenario] class S {
                #[Process] public function p(PhotoController $photos): void {
                    $file = new UploadedFile("/tmp/x", "C:\\\\me.jpeg", "image/jpeg", null, true);
                    Model::record("said", $photos->upload(Request::create("/", "POST"))->getStatusCode());
                    Model::record("said", $photos->upload(Request::create("/", "POST", files: ["photo" => $file, "more" => [$file, $file]]))->getContent());
                }
                #[AtEnd] public function ok(): bool { return Model::recorded("said") === [400, "[\"me.jpeg\",\"image\\\\/jpeg\",\"\\\\/var\\\\/photos\\\\/1.jpg\",2]"]; }
            }');
        self::assertSame('ok', $report->status, $report->toText() . json_encode($report->trace));
        self::assertStringContainsString('Uploaded files are names only', $report->toText());
    }
}
