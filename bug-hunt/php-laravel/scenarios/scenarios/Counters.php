<?php

namespace Scenarios;

use App\Models\{Counter, LooseCounter};
use Illuminate\Support\Facades\DB;
use TlaPhp\Php\Attribute\{AtEnd, Invariant, Process, Scenario};

/**
 * Expected (decided before running, from the source of Builder::updateOrCreate/firstOrCreate/createOrFirst):
 * BUG. The value is computed from a read before updateOrCreate(); both processes read 0 and write 1.
 */
#[Scenario]
class UpdateOrCreateReadModifyWrite
{
    #[Process(times: 2)]
    public function visit(): void
    {
        $views = Counter::where('page', 'home')->value('views') ?? 0;
        Counter::updateOrCreate(['page' => 'home'], ['views' => $views + 1]);
    }

    #[AtEnd]
    public function bothVisitsAreCounted(): bool
    {
        return Counter::where('page', 'home')->value('views') === 2;
    }
}

/**
 * Expected: OK. The unique index makes the loser of the insert find the row (createOrFirst), then increment() is one UPDATE.
 */
#[Scenario]
class FirstOrCreateThenIncrement
{
    #[Process(times: 2)]
    public function visit(): void
    {
        Counter::firstOrCreate(['page' => 'home'])->increment('views');
    }

    #[AtEnd]
    public function bothVisitsAreCounted(): bool
    {
        return Counter::count() === 1 && Counter::where('page', 'home')->value('views') === 2;
    }
}

/**
 * Expected: BUG. No unique index, so nothing stops two inserts: two rows for one page.
 */
#[Scenario]
class FirstOrCreateWithoutUniqueIndex
{
    #[Process(times: 2)]
    public function visit(): void
    {
        LooseCounter::firstOrCreate(['page' => 'home'])->increment('views');
    }

    #[AtEnd]
    public function oneRowPerPage(): bool
    {
        return LooseCounter::count() === 1;
    }
}

/**
 * Expected: BUG (a process throws). Under REPEATABLE READ the transaction's snapshot was taken by the first
 * SELECT, so after the insert is refused the SELECT of createOrFirst() (Builder.php:787) does not see the
 * winner's row, gets null, and rethrows. The same call outside a transaction is fine.
 */
#[Scenario(isolation: 'repeatable read')]
class FirstOrCreateInRepeatableRead
{
    #[Process(times: 2)]
    public function visit(): void
    {
        DB::transaction(function () {
            Counter::firstOrCreate(['page' => 'home'])->increment('views');
        });
    }

    #[AtEnd]
    public function bothVisitsAreCounted(): bool
    {
        return Counter::where('page', 'home')->value('views') === 2;
    }
}
