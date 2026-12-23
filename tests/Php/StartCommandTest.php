<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Cli\Application;
use TlaPhp\Php\Start\EffectReader;
use TlaPhp\Php\Start\Hints;
use TlaPhp\Php\Start\Sources;

/** `tla doctor` and `tla new`: what they say of a project, and that the scenarios they write run. */
final class StartCommandTest extends TestCase
{
    use RunsScenarioCode;

    private const string FIXTURES = __DIR__ . '/../fixtures/scenarios';

    /** @return array{int, string, string} exit code, output, errors */
    private static function tla(string ...$arguments): array
    {
        [$stdout, $stderr] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
        $code = (new Application($stdout, $stderr))->run(array_values($arguments));
        return [$code, (string) stream_get_contents($stdout, offset: 0), (string) stream_get_contents($stderr, offset: 0)];
    }

    public function testSaysWhatItSeesInAProject(): void
    {
        [$code, $text] = self::tla('doctor', self::FIXTURES . '/symfony');
        self::assertSame(0, $code);
        self::assertStringContainsString('Framework  Symfony 7.2', $text);
        self::assertStringContainsString('Database   MySQL, since nothing says which', $text);
        self::assertMatchesRegularExpression('/Tables +9: account, /', $text);
        self::assertStringContainsString('scenarios/WalletScenario.php', $text);
        self::assertStringContainsString("tla new 'ChargeBookingHandler::__invoke' --project", $text);

        [, $json] = self::tla('doctor', self::FIXTURES . '/symfony', '--json', '--all');
        $found = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['Symfony', '7.2'], $found['framework']);
        self::assertCount($found['hintsFound'], $found['hints']);
    }

    public function testSaysWhatKeepsScenariosFromRunning(): void
    {
        $this->addFile('composer.json', '{"autoload": {"psr-4": {"App\\\\": "src/"}}, "require": {"doctrine/orm": "^3.0"}}');
        $this->addFile('src/Order.php', '<?php class {');
        [$code, $text] = self::tla('doctor', $this->directory);
        self::assertSame(255, $code);
        self::assertStringContainsString("No scenario can run in this project yet:\n  src/Order.php:1: Syntax error", $text);
        self::assertStringContainsString("Files that do not parse:\n  {$this->directory}/src/Order.php", $text);
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideMethods(): iterable
    {
        yield 'a service of Symfony' => ['symfony', 'WalletService::spendRaw'];
        yield 'a handler of Messenger that calls another system' => ['symfony', 'ChargeBookingHandler'];
        yield 'a service of Laravel' => ['laravel', 'OrderService::place'];
        yield 'a job of Laravel that calls another system' => ['laravel', 'App\Jobs\ChargeOrder'];
    }

    #[DataProvider('provideMethods')]
    public function testWritesAScenarioThatRuns(string $project, string $method): void
    {
        $file = "{$this->directory}/scenarios/First.php";
        [$code, $said, $error] = self::tla('new', $method, '--project', self::FIXTURES . "/{$project}", '--output', $file);
        self::assertSame(0, $code, $error);
        self::assertStringContainsString("tla php {$file} --project ", $said);
        // It ends with a question that only its author can answer.
        [$code, $text, $error] = self::tla('php', $file, '--project', self::FIXTURES . "/{$project}");
        self::assertSame(12, $code, $text . $error);
        self::assertStringContainsString('::holds()', $text);

        self::assertSame(1, self::tla('new', $method, '--project', self::FIXTURES . "/{$project}", '--output', $file)[0], 'It must not write over a file');
    }

    public function testWritesWhatEachKindOfClassNeeds(): void
    {
        $this->addFile('composer.json', '{"autoload": {"psr-4": {"App\\\\": "src/"}}, "require": {"symfony/framework-bundle": "^8.0", "doctrine/orm": "^3.0"}}');
        $this->addFile('src/User.php', '<?php namespace App; use Doctrine\ORM\Mapping as ORM; #[ORM\Entity] class User implements \Symfony\Component\Security\Core\User\UserInterface { #[ORM\Id, ORM\GeneratedValue, ORM\Column] public ?int $id = null; #[ORM\Column] public string $name; public function getRoles(): array { return []; } public function eraseCredentials(): void {} public function getUserIdentifier(): string { return $this->name; } }');
        $this->addFile('src/Coupon.php', '<?php namespace App; use Doctrine\ORM\Mapping as ORM; #[ORM\Entity] class Coupon { #[ORM\Id, ORM\GeneratedValue, ORM\Column] public ?int $id = null; #[ORM\Column(unique: true)] public string $code; #[ORM\Column] public int $uses = 0; #[ORM\ManyToOne] public ?User $owner = null; }');
        $this->addFile('src/Kind.php', '<?php namespace App; enum Kind: string { case Web = "web"; case Shop = "shop"; }');
        $this->addFile('src/Redeem.php', '<?php namespace App; final class Redeem { public string $code; public Kind $kind; public ?string $note = null; }');
        $this->addFile('src/Checkout.php', '<?php namespace App;
            use Doctrine\ORM\EntityManagerInterface; use Symfony\Bundle\SecurityBundle\Security;
            final class Checkout { public function __construct(private EntityManagerInterface $em, private Security $security) {}
                public function redeem(Redeem $redeem, string $code, \DateTimeInterface $at, Kind $kind, array $tags = []): void {
                    $coupon = $this->em->getRepository(Coupon::class)->findOneBy(["code" => $redeem->code]);
                    if ($coupon->uses >= 1) { throw new \DomainException("Used"); }
                    $coupon->uses++; $coupon->owner = $this->security->getUser(); $this->em->flush();
                } }');
        $this->addFile('src/CloseDay.php', '<?php namespace App;
            use Symfony\Component\Console\Command\Command; use Symfony\Component\Console\Input\{InputArgument, InputInterface}; use Symfony\Component\Console\Output\OutputInterface;
            final class CloseDay extends Command { public function __construct(private \Doctrine\ORM\EntityManagerInterface $em) { parent::__construct("app:close"); }
                protected function configure(): void { $this->addArgument("shop", InputArgument::REQUIRED); }
                protected function execute(InputInterface $input, OutputInterface $output): int { $this->em->getRepository(Coupon::class)->findAll(); $this->em->flush(); return (int) $input->getArgument("shop") - 1; } }');

        [, $text] = self::tla('new', 'Checkout::redeem', '--project', $this->directory, '--stdout');
        foreach (['$redeem = new Redeem();', "\$redeem->code = 'code';", '$redeem->kind = Kind::Web;', "\$checkout->redeem(\$redeem, 'code', new \\DateTimeImmutable(), Kind::Web);", "Rows::add(Coupon::class, ['code' => 'code']);", '$security->login($em->find(User::class, $this->user));', 'without a lock'] as $part) {
            self::assertStringContainsString($part, $text);
        }
        // The user comes first, since the coupon has a foreign key to it.
        self::assertLessThan(strpos($text, 'Rows::add(Coupon'), strpos($text, 'Rows::add(User'));

        [, $command] = self::tla('new', 'App\CloseDay', '--project', $this->directory, '--stdout');
        self::assertStringContainsString("\$command->run(new ArrayInput(['shop' => '1']), new NullOutput());", $command);

        foreach (['Checkout' => $text, 'CloseDay' => $command] as $name => $code) {
            $this->addFile("scenarios/{$name}.php", $code);
            [$exit, $said, $error] = self::tla('php', "{$this->directory}/scenarios/{$name}.php");
            self::assertSame(12, $exit, $said . $error);
        }
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function provideMistakes(): iterable
    {
        $project = ['--project', self::FIXTURES . '/symfony'];
        yield 'no class' => [['new'], 'tla doctor'];
        yield 'a class that is not there' => [['new', 'Wallet2', ...$project], 'There is no class Wallet2'];
        yield 'part of a name' => [['new', 'Wall::x', ...$project], 'Near it: App\Entity\Wallet'];
        yield 'which method' => [['new', 'WalletService', ...$project], 'Which method of App\Service\WalletService? It has'];
        yield 'a method that is not there' => [['new', 'WalletService::pay', ...$project], 'has no method pay(). It has'];
        yield 'an option' => [['doctor', '--al'], 'unexpected --al'];
        yield 'no project' => [['doctor', '/proc'], 'is not a project'];
    }

    /** @param list<string> $arguments */
    #[DataProvider('provideMistakes')]
    public function testSaysWhatIsWrongWithACommand(array $arguments, string $message): void
    {
        [$code, , $error] = self::tla(...$arguments);
        self::assertSame(1, $code);
        self::assertStringContainsString($message, $error);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function provideHints(): iterable
    {
        yield 'a check and a write' => ['$o = Order::find(1); if ($o->total > 5) { return; } $o->save();', ['order']];
        yield 'a lock before the read' => ['DB::transaction(function () { $o = Order::lockForUpdate()->find(1); if ($o->total > 5) { return; } $o->save(); });', []];
        yield 'a lock after the check' => ['$o = Order::find(1); if ($o->total > 5) { return; } DB::transaction(function () use ($o) { Order::whereKey(1)->lockForUpdate()->first(); $o->update(["total" => 1]); });', ['order']];
        yield 'a second check under the lock' => ['$o = Order::find(1); if ($o->total > 5) { return; } DB::transaction(function () { $o = Order::lockForUpdate()->find(1); if ($o->total > 5) { return; } $o->save(); });', []];
        yield 'a sum' => ['$o = Order::find(1); $o->total = $o->total + 1; $o->save();', ['order']];
        yield 'one statement' => ['Order::whereKey(1)->increment("total");', []];
        yield 'SQL' => ['$n = DB::select("select total from orders"); if ($n[0]->total > 1) { DB::statement("update orders set total = 0"); }', ['order']];
        yield 'two writes' => ['Order::create([]); Order::create([]);', ['crash']];
        yield 'two writes in one transaction' => ['DB::transaction(function () { Order::create([]); Order::create([]); });', []];
        yield 'one of two writes' => ['if (rand(0, 1)) { Order::create([]); return; } Order::create([]);', []];
        yield 'a job in a transaction' => ['DB::transaction(function () { Order::create([]); Ship::dispatch(1); });', ['send']];
        yield 'a job after it' => ['DB::transaction(function () { Order::create([]); }); Ship::dispatch(1);', []];
        yield 'another system' => ['Http::post("x"); Order::create([]);', ['call']];
        yield 'work without a database' => ['$list = collect([1]); if ($list->first() > 1) { $list->push(2); }', []];
        yield 'an object from before the lock' => ['DB::transaction(function () use ($given) { $o = Order::lockForUpdate()->find($given->parent_id); $o->update(["total" => 1]); $given->update(["total" => 2]); });', ['old']];
        yield 'an object that is read again' => ['DB::transaction(function () use ($given) { $o = Order::lockForUpdate()->find($given->id); $o->update(["total" => $given->parent_id]); });', []];
        yield 'an object that is refreshed' => ['DB::transaction(function () use ($given) { Order::lockForUpdate()->find(1); $given->refresh(); $given->update(["total" => $given->total + 1]); });', []];
        yield 'a relation' => ['$c = $given->customer; if ($c->credit < 1) { return; } $c->update(["credit" => $c->credit - 1]);', ['order']];
        yield 'rows in chunks' => ['Order::where("open", 1)->chunkById(100, function ($orders) { foreach ($orders as $o) { $o->update(["total" => $o->total + 1]); } });', ['order']];
        yield 'each row' => ['Order::where("open", 1)->each(fn ($o) => $o->update(["total" => $o->total + 1]));', ['order']];
        yield 'in a method of its own' => ['$this->check(Order::find(1)); $this->pay();', ['order']];
    }

    /** @param list<string> $kinds */
    #[DataProvider('provideHints')]
    public function testGuessesWhereTheOrderMatters(string $body, array $kinds): void
    {
        $this->addFile('composer.json', '{"autoload": {"psr-4": {"App\\\\": "app/"}}, "require": {"laravel/framework": "^13.0"}}');
        $this->addFile('app/Order.php', '<?php namespace App; class Order extends \Illuminate\Database\Eloquent\Model { public function customer() { return $this->belongsTo(Customer::class); } }');
        $this->addFile('app/Customer.php', '<?php namespace App; class Customer extends \Illuminate\Database\Eloquent\Model {}');
        $this->addFile('app/Ship.php', '<?php namespace App; class Ship implements \Illuminate\Contracts\Queue\ShouldQueue { use \Illuminate\Foundation\Queue\Queueable; }');
        $this->addFile('app/Checkout.php', "<?php namespace App; use Illuminate\\Support\\Facades\\{DB, Http}; class Checkout { public function run(Order \$given) { {$body} } private function check(Order \$o) { if (\$o->total > 5) { throw new \\Exception(); } } private function pay() { Order::query()->update(['total' => 0]); } }");
        $sources = new Sources($this->directory);
        self::assertSame($kinds, array_keys((new Hints($sources, new EffectReader($sources)))->look('App\Checkout', 'run')));
    }

    /** Without a framework there are only texts of SQL: they say what is read, what is written, and which tables there are. */
    public function testReadsTheSqlOfPlainPhp(): void
    {
        $this->addFile('composer.json', '{"autoload": {"psr-4": {"App\\\\": "app/"}}}');
        $this->addFile('app/Seats.php', <<<'PHP'
            <?php
            namespace App;
            final class Seats
            {
                public function __construct(private \PDO $db) {}
                public function book(int $show, string $name): void
                {
                    $sql = 'SELECT seats FROM shows WHERE id = ?';
                    $query = $this->db->prepare($sql);
                    $query->execute([$show]);
                    if ($query->fetchColumn() < 1) {
                        throw new \DomainException('full');
                    }
                    $this->db->prepare('INSERT INTO bookings (show_id, name, booked_at) VALUES (?, ?, NOW())')->execute([$show, $name]);
                    $this->db->prepare('UPDATE shows SET seats = seats - 1 WHERE id = ?')->execute([$show]);
                }
                public function count(int $show): void
                {
                    $query = $this->db->query('SELECT * FROM shows WHERE id = 1');
                    $row = $query->fetch();
                    $this->db->prepare('UPDATE shows SET seats = ? WHERE id = ?')->execute([$row['seats'] - 1, $show]);
                }
                public function safe(int $show): void
                {
                    $update = $this->db->prepare('UPDATE shows SET seats = seats - 1 WHERE id = ? AND seats > 0');
                    $update->execute([$show]);
                    if ($update->rowCount() === 0) {
                        throw new \DomainException('full');
                    }
                }
            }
            PHP);
        $reader = new EffectReader($sources = new Sources($this->directory));
        $hints = new Hints($sources, $reader);
        $kinds = static fn (string $method): array => array_keys($hints->look('App\Seats', $method));
        self::assertSame([['order', 'crash'], ['order'], []], [$kinds('book'), $kinds('count'), $kinds('safe')]);
        self::tla('new', 'Seats::book', '--project', $this->directory);
        $file = "{$this->directory}/scenarios/SeatsBookScenario.php";
        $text = (string) file_get_contents($file);
        self::assertStringContainsString("Model::table('shows', ['id' => 'integer', 'seats' => 'integer']);", $text);
        self::assertStringContainsString("Model::table('bookings', ['id' => 'integer', 'show_id' => 'integer', 'name' => 'string', 'booked_at' => 'datetime']);", $text);
        self::assertStringContainsString("Rows::add('shows', ['seats' => 1]);", $text);
        // The rule that it proposes finds the bug.
        file_put_contents($file, str_replace(['        // return ', '        return false;'], ['        return ', ''], $text));
        self::assertSame(12, self::tla('php', $file)[0]);
        self::assertStringContainsString('seats 0 -> -1', self::tla('php', $file)[1]);
    }

    /** Each of 60 methods calls all of them in the ways of a branch: there are more ways through them than anyone can follow. */
    public function testLooksAtMethodsThatAllCallEachOther(): void
    {
        $methods = '';
        for ($i = 0; $i < 60; $i++) {
            $calls = implode('', array_map(static fn (int $j) => " if (\$n > {$j}) { \$this->do{$j}(\$n); }", range(0, 59)));
            $methods .= "public function do{$i}(int \$n): void {{$calls} \$this->db->exec('UPDATE shows SET seats = {$i}'); }\n";
        }
        $this->addFile('composer.json', '{"autoload": {"psr-4": {"App\\\\": "src/"}}}');
        $this->addFile('src/Knot.php', "<?php\nnamespace App;\nfinal class Knot\n{\npublic function __construct(private \\PDO \$db) {}\n{$methods}}\n");
        $reader = new EffectReader(new Sources($this->directory));
        $start = microtime(true);
        self::assertNotSame([], $reader->read('App\Knot', 'do0'));
        self::assertLessThan(20, microtime(true) - $start);
    }

    public function testDoctorTakesTheProjectLikeTheOthers(): void
    {
        $this->addFile('composer.json', '{}');
        self::assertSame(self::tla('doctor', $this->directory)[1], self::tla('doctor', '--project', $this->directory)[1]);
    }

    /** The user is logged in for the methods that ask, and an object of an SDK is made by hand. */
    public function testLogsInOnlyWhereSomebodyAsks(): void
    {
        $this->addFile('composer.json', '{"autoload": {"psr-4": {"App\\\\": "src/"}}}');
        $this->addFile('src/User.php', '<?php namespace App; use Doctrine\ORM\Mapping as ORM; #[ORM\Entity] class User implements \Symfony\Component\Security\Core\User\UserInterface { #[ORM\Id, ORM\GeneratedValue, ORM\Column] public ?int $id = null; #[ORM\Column] public string $name; }');
        $this->addFile('src/Shop.php', '<?php namespace App; use Symfony\Bundle\SecurityBundle\Security; class Shop { public function __construct(private Security $security, private Who $who) {} public function paid(\Stripe\PaymentIntent $intent): void {} public function mine(): void { $this->who->ask(); } }');
        $this->addFile('src/Who.php', '<?php namespace App; use Symfony\Bundle\SecurityBundle\Security; class Who { public function __construct(private Security $security) {} public function ask(): mixed { return $this->security->getUser(); } }');
        [, $text] = self::tla('new', 'Shop::paid', '--project', $this->directory, '--stdout');
        self::assertStringNotContainsString('login', $text);
        self::assertStringContainsString("\$shop->paid(PaymentIntent::constructFrom(['id' => 'intent_1']));", $text);
        self::assertStringContainsString('$security->login(', self::tla('new', 'Shop::mine', '--project', $this->directory, '--stdout')[1]);
    }

    public function testStartsACommandOfLaravelWithArtisan(): void
    {
        $this->addFile('composer.json', '{"autoload": {"psr-4": {"App\\\\": "app/"}}, "require": {"laravel/framework": "^13.0"}}');
        $this->addFile('app/Close.php', '<?php namespace App; class Close extends \Illuminate\Console\Command { protected $signature = "shop:close {shop : which one} {day?} {rest?*} {--force} {items*}"; public function handle() {} }');
        [$code, $text, $errors] = self::tla('new', 'Close::handle', '--project', $this->directory, '--stdout');
        self::assertSame(0, $code, $errors);
        self::assertStringContainsString("Artisan::call(Close::class, ['shop' => '1', 'items' => '1']);", $text);
    }

    /** The rows that a method reaches through relations are there too, the parents first, with the columns that the migrations have. */
    public function testAddsTheRowsOfRelations(): void
    {
        $this->addFile('composer.json', '{"autoload": {"psr-4": {"App\\\\": "app/"}}, "require": {"laravel/framework": "^13.0"}}');
        $this->addFile('app/Member.php', '<?php namespace App; class Member extends \Illuminate\Database\Eloquent\Model { public function plan() { return $this->hasOne(Plan::class); } }');
        $this->addFile('app/Plan.php', '<?php namespace App; class Plan extends \Illuminate\Database\Eloquent\Model { public $timestamps = false; public function member() { return $this->belongsTo(Member::class); } }');
        $this->addFile('app/Visit.php', '<?php namespace App; class Visit extends \Illuminate\Database\Eloquent\Model { public function member() { return $this->belongsTo(Member::class); } }');
        $this->addFile('app/Desk.php', '<?php namespace App; class Desk { public function enter(Visit $visit) { $plan = $visit->member->plan; if ($plan->left < 1) { throw new \DomainException("none left"); } $plan->update(["left" => $plan->left - 1]); } }');
        $this->addFile('database/migrations/1_all.php', '<?php use Illuminate\Database\Schema\Blueprint; use Illuminate\Support\Facades\Schema; return new class extends \Illuminate\Database\Migrations\Migration { public function up(): void {
            Schema::create("members", function (Blueprint $t) { $t->id(); $t->string("name"); $t->timestamps(); });
            Schema::create("plans", function (Blueprint $t) { $t->id(); $t->foreignId("member_id")->constrained(); $t->unsignedInteger("left"); $t->index("left"); });
            Schema::create("visits", function (Blueprint $t) { $t->id(); $t->foreignId("member_id")->constrained(); $t->timestamps(); });
        } };');
        [$code, $text, $errors] = self::tla('new', 'Desk::enter', '--project', $this->directory, '--stdout');
        self::assertSame(0, $code, $errors);
        self::assertMatchesRegularExpression('/Rows::add\(Member::class\); \/\/ also: name\n.*Rows::add\(Visit::class\); \/\/ also: member_id\n.*Rows::add\(Plan::class\); \/\/ also: member_id, left\n/', $text);
    }
}
