<?php
namespace Scenarios;
use App\Models\{Coupon, Invoice, Line, Member, Seat, Wallet};
use Illuminate\Database\{QueryException, UniqueConstraintViolationException};
use Illuminate\Support\Facades\{Cache, DB, Redis};
use TlaPhp\Php\Attribute\{AtEnd, Invariant, Process, Scenario};
use TlaPhp\Php\Model;

/** ok: the unique key ignores case. */
#[Scenario] class SameMailOtherCase
{
    #[Process] public function a(): void { $this->add('Ana@x.com'); }
    #[Process] public function b(): void { $this->add('ana@x.com'); }
    private function add(string $mail): void { try { Member::create(['email' => $mail]); Model::record('in'); } catch (UniqueConstraintViolationException) { Model::record('out'); } }
    #[AtEnd] public function one(): bool { return Member::count() === 1 && count(Model::recorded('out')) === 1; }
}
/** BUG: exists() by lower case in PHP does not help against the race. */
#[Scenario] class CheckThenThrow
{
    #[Process(times: 2)] public function add(): void { if (!Member::where('email', 'ANA@X.COM')->exists()) { Member::create(['email' => 'ana@x.com']); } Model::record('answered'); }
    #[AtEnd] public function everyoneIsAnswered(): bool { return count(Model::recorded('answered')) === 2; }
}
/** ok: the unsigned column refuses the second, with an error. */
#[Scenario] class UnsignedWallet
{
    public function setUp(): void { Wallet::create(['cents' => 10]); }
    #[Process(times: 2)] public function pay(): void { Wallet::whereKey(1)->decrement('cents', 7); Model::record('paid'); }
    #[Invariant] public function neverTooMuch(): bool { return count(Model::recorded('paid')) <= 1; }
}
/** BUG: max() + 1. */
#[Scenario] class NextNumber
{
    #[Process(times: 2)] public function make(): void { Invoice::create(['number' => (int) Invoice::max('number') + 1]); Model::record('made'); }
    #[AtEnd] public function both(): bool { return count(Model::recorded('made')) === 2; }
}
/** ok: retried on the unique key. */
#[Scenario] class NextNumberRetried
{
    #[Process(times: 2)] public function make(): void { for ($i = 0; $i < 3; $i++) { try { Invoice::create(['number' => (int) Invoice::max('number') + 1]); Model::record('made'); return; } catch (UniqueConstraintViolationException) { } } }
    #[AtEnd] public function both(): bool { return count(Model::recorded('made')) === 2 && Invoice::count() === 2; }
}
/** BUG at repeatable read: the snapshot goes on showing the old maximum, three times. */
#[Scenario(isolation: 'repeatable read')] class NextNumberRetriedInside
{
    public function setUp(): void { Invoice::create(['number' => 1]); }
    #[Process(times: 2)] public function make(): void { DB::transaction(function () { for ($i = 0; $i < 3; $i++) { try { Invoice::create(['number' => (int) Invoice::max('number') + 1]); Model::record('made'); return; } catch (UniqueConstraintViolationException) { } } }); }
    #[AtEnd] public function both(): bool { return count(Model::recorded('made')) === 2; }
}
/** BUG: sum() is text, so the strict comparison is never true: one process is enough. */
#[Scenario] class StrictSum
{
    public function setUp(): void { Wallet::create(['cents' => 5]); Wallet::create(['cents' => 5]); }
    #[Process] public function check(): void { Model::record('equal', Wallet::sum('cents') === 10); }
    #[AtEnd] public function equal(): bool { return Model::recorded('equal') === [true]; }
}
/** BUG: a line for an invoice that another one deletes: the cascade or an error of the key. */
#[Scenario] class LineOfDeleted
{
    public function setUp(): void { Invoice::create(['number' => 1]); }
    #[Process] public function add(): void { if (Invoice::whereKey(1)->exists()) { Line::create(['invoice_id' => 1, 'cents' => 3]); Model::record('added'); } else { Model::record('gone'); } }
    #[Process] public function drop(): void { Invoice::whereKey(1)->delete(); }
    #[AtEnd] public function answered(): bool { return count(Model::recorded('added')) + count(Model::recorded('gone')) === 1; }
}
/** ok: Cache::add is atomic, with a number that comes back as text. */
#[Scenario] class AddOnce
{
    #[Process(times: 3)] public function run(): void { if (Cache::add('job', 1, 60)) { Model::record('ran'); } }
    #[AtEnd] public function once(): bool { return count(Model::recorded('ran')) === 1; }
}
/** BUG: a seat is taken by swapping two updates: a deadlock ends one. */
#[Scenario] class SwapSeats
{
    public function setUp(): void { Seat::create(['code' => 'A']); Seat::create(['code' => 'B']); }
    #[Process] public function a(): void { DB::transaction(function () { Seat::whereKey(1)->update(['member_id' => 1]); Seat::whereKey(2)->update(['member_id' => 2]); }); Model::record('done'); }
    #[Process] public function b(): void { DB::transaction(function () { Seat::whereKey(2)->update(['member_id' => 2]); Seat::whereKey(1)->update(['member_id' => 1]); }); Model::record('done'); }
    #[AtEnd] public function bothDone(): bool { return count(Model::recorded('done')) === 2; }
}
/** ok: one statement does both. */
#[Scenario] class ClaimSeat
{
    public function setUp(): void { Seat::create(['code' => 'A']); }
    #[Process] public function a(): void { $this->claim(1); }
    #[Process] public function b(): void { $this->claim(2); }
    private function claim(int $who): void { if (Seat::where('code', 'a')->whereNull('member_id')->update(['member_id' => $who])) { Model::record('has', $who); } }
    #[AtEnd] public function oneHas(): bool { return Model::recorded('has') === [Seat::find(1)->member_id]; }
}
/** BUG: the lock is on rows that do not exist yet; at read committed nothing is locked. */
#[Scenario(isolation: 'read committed')] class CouponByLock
{
    #[Process(times: 2)] public function use(): void { DB::transaction(function () { $c = Coupon::where('code', 'X')->lockForUpdate()->first(); if ($c === null) { Coupon::create(['code' => 'X', 'uses' => 1]); } else { $c->increment('uses'); } }); }
    #[AtEnd] public function oneRow(): bool { return Coupon::count() === 1; }
}
/** ok: upsert counts both. */
#[Scenario] class UpsertCounts
{
    #[Process(times: 2)] public function add(): void { DB::table('invoices')->upsert([['number' => 7]], ['number'], ['number']); Model::record('ok'); }
    #[AtEnd] public function one(): bool { return Invoice::count() === 1 && count(Model::recorded('ok')) === 2; }
}
/** BUG: a mail that is too long is an error, every time. */
#[Scenario] class TooLong
{
    #[Process] public function add(): void { Member::create(['email' => 'a.very.long.name@example.com']); Model::record('in'); }
    #[AtEnd] public function in(): bool { return count(Model::recorded('in')) === 1; }
}
