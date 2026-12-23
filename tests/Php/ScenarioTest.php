<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\Run\World\ScenarioReport;
use TlaPhp\Php\ScenarioRunner;

/** Applications written as the users of each framework write them: the bug is found, and its fix passes. */
final class ScenarioTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../fixtures/scenarios';

    /** @param array<string, mixed> $settings */
    private static function run_(string $file, string $class, array $settings = []): ScenarioReport
    {
        foreach ((new ScenarioRunner(self::FIXTURES . "/{$file}", $class, $settings, 20_000, null))->run() as $result) {
            if ($result instanceof \Throwable) {
                throw $result;
            }
            return $result;
        }
        self::fail("There is no scenario {$class} in {$file}");
    }

    /** @return iterable<string, array{string, string, string, string}> file, class, what is violated, and text of the last step of the user's code */
    public static function provideBugs(): iterable
    {
        $bugs = [
            ['plain/Transfer.php', 'Transfer', '', ''],
            ...(PHP_VERSION_ID < 80400 ? [] : [['numbers/Interest.php', 'LostInterest', 'nothingIsLost', 'Interest.php']]),
            ['laravel/scenarios/PlaceOrderScenario.php', 'PlaceOrderScenario', 'stockIsNeverNegative', 'OrderService.php'],
            ['laravel/scenarios/CouponScenario.php', 'CouponScenario', 'usedOnce', 'CouponService.php'],
            ['laravel/scenarios/ChargeScenario.php', 'ChargeScenario', 'chargedOnce', 'ChargeOrder.php'],
            ['laravel/scenarios/CheckoutScenario.php', 'CheckoutScenario', 'orderIsPaid', 'OrderController.php'],
            ['laravel/scenarios/AfterCommitScenarios.php', 'WaitsTooShort', 'bothFinished', ''],
            ['laravel-redis/scenarios/TicketScenario.php', 'TicketScenario', 'isNotOversold', 'TicketController.php'],
            ['symfony/scenarios/BookingScenario.php', 'BookingScenario', 'noSeatIsSoldTwice', 'BookingService.php'],
            ['symfony/scenarios/BookingScenario.php', 'BookingLockedLateScenario', 'noSeatIsSoldTwice', 'BookingService.php'],
            ['symfony/scenarios/WalletScenario.php', 'WalletScenario', 'onlyWhatThereWas', 'WalletService.php'],
            ['symfony/scenarios/ChargeScenario.php', 'ChargeScenario', 'everyBookingIsPaidOnce', 'CheckoutService.php'],
            ['symfony/scenarios/ChargeScenario.php', 'ChargeCrashScenario', 'everyBookingIsPaidOnce', 'ChargeBookingHandler.php'],
            ['codeigniter/scenarios/SellScenario.php', 'SellScenario', 'noSeatIsSoldTwice', '.php'],
            ['codeigniter/scenarios/VoucherScenario.php', 'VoucherScenario', 'oneGiftPerVoucher', 'TicketOffice.php'],
            ['cakephp/scenarios/OrderScenario.php', 'OrderScenario', 'nothingIsSoldTwice', 'OrderService.php'],
            ['cakephp/scenarios/RegisterScenario.php', 'RegisterScenario', 'everyoneIsAnswered', 'OrderService.php'],
            ['laminas/scenarios/BidScenario.php', 'BidScenario', 'theLotShowsTheHighestBid', 'BidService.php'],
            ['slim/scenarios/RedeemScenario.php', 'RedeemScenario', 'theCouponIsUsedOnce', 'PdoCouponRepository.php'],
            ['yii2/scenarios/EnrollScenario.php', 'EnrollScenario', 'noOneSitsOnTheFloor', 'EnrollmentService.php'],
            ['yii2/scenarios/ChargeScenario.php', 'ChargeScenario', 'chargedOnce', 'ChargeJob.php'],
            ['yii2/scenarios/MutexScenario.php', 'MutexScenario', 'bothImported', ''],
            ['yii3/scenarios/MutexScenario.php', 'MutexScenario', 'bothImported', ''],
            ['yii3/scenarios/TransferScenario.php', 'TransferScenario', 'everyBalanceIsTheSumOfItsEntries', 'TransferService.php'],
            ['yii3/scenarios/TransferScenario.php', 'TransferLockedScenario', 'bothAreDone', 'TransferService.php'],
        ];
        foreach ($bugs as $bug) {
            yield "{$bug[0]} {$bug[1]}" => $bug;
        }
    }

    #[DataProvider('provideBugs')]
    public function testFindsTheBug(string $file, string $class, string $property, string $source): void
    {
        $report = self::run_($file, $class);
        self::assertSame('violation', $report->status, $report->toText());
        self::assertSame(12, $report->exitCode);
        self::assertStringContainsString($property, (string) $report->violated);
        $files = array_filter(array_column($report->trace, 'file'));
        self::assertNotSame([], preg_grep('~' . preg_quote($source, '~') . '$~', $files), $report->toText());
        foreach ($report->trace as $step) {
            // Every step in code is at a place of the application, never of a stub.
            self::assertStringNotContainsString('/stubs/', (string) $step['file']);
            self::assertSame($step['file'] === null, $step['line'] === null);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideCorrect(): iterable
    {
        $correct = [
            ...(PHP_VERSION_ID < 80400 ? [] : [['numbers/Interest.php', 'KeptInterest']]),
            ['laravel/scenarios/PlaceOrderScenario.php', 'PlaceOrderLockedScenario'],
            ['laravel/scenarios/CouponScenario.php', 'CouponFixedScenario'],
            ['laravel/scenarios/ChargeScenario.php', 'ChargeWithKeyScenario'],
            ['laravel/scenarios/CheckoutScenario.php', 'CheckoutAfterCommitScenario'],
            ['laravel/scenarios/CheckoutScenario.php', 'CheckoutDatabaseQueueScenario'],
            ['laravel/scenarios/AfterCommitScenarios.php', 'NestedOrder'],
            ['laravel/scenarios/AfterCommitScenarios.php', 'SiblingRollsBack'],
            ['laravel/scenarios/AfterCommitScenarios.php', 'UniqueRolledBack'],
            ['laravel/scenarios/AfterCommitScenarios.php', 'UniqueExpired'],
            ['laravel/scenarios/AfterCommitScenarios.php', 'WaitsLongEnough'],
            ['laravel/behavior/Eloquent.php', 'Eloquent'],
            ['laravel/behavior/Support.php', 'Support'],
            ['symfony/scenarios/BookingScenario.php', 'BookingLockedScenario'],
            ['symfony/scenarios/WalletScenario.php', 'WalletVersionScenario'],
            ['symfony/scenarios/WalletScenario.php', 'WalletLockScenario'],
            ['symfony/scenarios/ChargeScenario.php', 'ChargeAfterScenario'],
            ['symfony/behavior/Doctrine.php', 'Doctrine'],
            ['symfony/behavior/Components.php', 'Components'],
            ['symfony-wiring/behavior/Wiring.php', 'Wiring'],
            ['symfony-messenger/scenarios/MessengerScenarios.php', 'AfterCurrentBusScenario'],
            ['symfony-messenger/scenarios/MessengerScenarios.php', 'DroppedScenario'],
            ['symfony-messenger/scenarios/MessengerScenarios.php', 'RetryScenario'],
            ['symfony-messenger/scenarios/MessengerScenarios.php', 'RetryAfterDropScenario'],
            ['symfony-messenger/scenarios/MessengerScenarios.php', 'CacheScenario'],
            ['laravel-redis/scenarios/TicketScenario.php', 'TicketSafelyScenario'],
            ['laravel-redis/behavior/Application.php', 'Application'],
            ['laravel-redis/behavior/Application.php', 'Touches'],
            ['laravel-redis/behavior/Application.php', 'AfterResponse'],
            ['codeigniter/scenarios/SellScenario.php', 'SellAtomicallyScenario'],
            ['codeigniter/scenarios/VoucherScenario.php', 'VoucherCheckedScenario'],
            ['codeigniter/behavior/CodeIgniter.php', 'CodeIgniter'],
            ['cakephp/scenarios/OrderScenario.php', 'OrderLockedScenario'],
            ['cakephp/scenarios/RegisterScenario.php', 'RegisterSafelyScenario'],
            ['cakephp/behavior/CakePHP.php', 'CakePHP'],
            ['laminas/scenarios/BidScenario.php', 'BidSafelyScenario'],
            ['laminas/behavior/Laminas.php', 'Laminas'],
            ['slim/scenarios/RedeemScenario.php', 'RedeemAtomicallyScenario'],
            ['slim/behavior/Slim.php', 'Slim'],
            ['yii2/scenarios/EnrollScenario.php', 'EnrollLockedScenario'],
            ['yii2/scenarios/EnrollScenario.php', 'EnrollVersionedScenario'],
            ['yii2/scenarios/ChargeScenario.php', 'ChargeOnceScenario'],
            ['yii2/behavior/Yii2.php', 'Yii2'],
            ['yii3/scenarios/TransferScenario.php', 'TransferInOrderScenario'],
            ['yii3/behavior/Yii3.php', 'Yii3'],
        ];
        foreach ($correct as $one) {
            yield "{$one[0]} {$one[1]}" => $one;
        }
    }

    #[DataProvider('provideCorrect')]
    public function testPassesWhatIsCorrect(string $file, string $class): void
    {
        $report = self::run_($file, $class);
        self::assertSame('ok', $report->status, $report->toText());
        self::assertSame(0, $report->exitCode);
        self::assertNotSame([], $report->properties);
    }

    /** @return iterable<string, array{string, int}> what Laravel 13.48 does on MySQL 8.4, in 300 rounds of real processes each */
    public static function provideLocks(): iterable
    {
        $exitCodes = [
            'ChildThenParentRC' => 12, 'ParentThenChildRC' => 0, 'BookIfFreeRC' => 12, 'BookWithRetriesRC' => 12, 'VisitInTransactionRC' => 0, 'ReadThenVisitRC' => 0, 'MarkOnceRC' => 0,
            'ChildThenParentRR' => 12, 'ParentThenChildRR' => 0, 'BookIfFreeRR' => 12, 'BookWithRetriesRR' => 0, 'VisitInTransactionRR' => 12, 'ReadThenVisitRR' => 12, 'MarkOnceRR' => 0,
        ];
        foreach ($exitCodes as $class => $exitCode) {
            yield $class => [$class, $exitCode];
        }
    }

    #[DataProvider('provideLocks')]
    public function testLocksAsMySqlDoes(string $class, int $exitCode): void
    {
        $report = self::run_('locks-laravel/scenarios/Locks.php', $class);
        self::assertSame($exitCode, $report->exitCode, $report->toText());
    }
}
