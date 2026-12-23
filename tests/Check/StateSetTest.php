<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Check;

use PHPUnit\Framework\TestCase;
use TlaPhp\Check\StateSet;

final class StateSetTest extends TestCase
{
    public function testNumbersStatesAndRemembersWhereTheyCameFrom(): void
    {
        $set = new StateSet();
        $fingerprint = static fn (int $state) => hash('xxh128', "state {$state}", true);
        // Enough for the table to grow several times.
        for ($state = 0; $state < 30000; $state++) {
            self::assertSame($state, $set->add($fingerprint($state), $state < 3 ? null : intdiv($state, 3)));
        }
        self::assertCount(30000, $set);
        self::assertSame(3, $set->countInitial());
        for ($state = 0; $state < 30000; $state += 7) {
            self::assertSame($state, $set->find($fingerprint($state)));
        }
        self::assertNull($set->find($fingerprint(30000)));
        self::assertSame([2, 6, 20, 61, 185], $set->pathTo(185));
        self::assertSame([$fingerprint(185), $fingerprint(0), $fingerprint(29999)], $set->getFingerprints([185, 0, 29999]));
    }

    public function testIsNotFooledByBytesAcrossTwoEntries(): void
    {
        $set = new StateSet();
        // The number of the first state and its last bytes look like the start of the second.
        $set->add("\x00\x00\x00" . str_repeat("\x00", 13));
        $set->add("\x00\x00\x00" . str_repeat("\x01", 13));
        self::assertNull($set->find(str_repeat("\x00", 7) . str_repeat("\x01", 9)));
        self::assertSame(1, $set->find("\x00\x00\x00" . str_repeat("\x01", 13)));
    }
}
