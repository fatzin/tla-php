<?php

declare(strict_types=1);

namespace TlaPhp\Tests\PHPUnit;

use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\Run\Budget;
use TlaPhp\PHPUnit\ChecksEveryOrder;

final class ChecksEveryOrderTest extends TestCase
{
    use ChecksEveryOrder;

    private const string FIXTURES = __DIR__ . '/../fixtures/php';

    public function testPassesWhenNothingIsFound(): void
    {
        $limit = ini_get('memory_limit');
        self::assertHoldsInEveryOrder(self::FIXTURES . '/FixedAccount.php');
        self::assertSame($limit, ini_get('memory_limit'));
        self::assertFalse(class_exists(\TlaPhp\Tests\Fixtures\Php\FixedAccount::class, false));
    }

    public function testFailsWithTheSteps(): void
    {
        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage('3. withdraw(amount: 1)  (line 40)');
        self::assertHoldsInEveryOrder(self::FIXTURES . '/Account.php');
    }

    public function testFailsWithTheMessageWhenSomethingCannotBeChecked(): void
    {
        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage('does not declare the class Nope');
        self::assertHoldsInEveryOrder(self::FIXTURES . '/Account.php', '--class', 'Nope');
    }

    public function testALimitOfOneTestIsNotThatOfTheNext(): void
    {
        self::runTlaPhp(self::FIXTURES . '/FixedAccount.php', '--max-seconds', '1');
        self::assertSame(1, Budget::$seconds);
        self::assertHoldsInEveryOrder(self::FIXTURES . '/FixedAccount.php');
        self::assertNull(Budget::$seconds);
    }
}
