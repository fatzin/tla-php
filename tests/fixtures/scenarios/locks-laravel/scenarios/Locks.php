<?php
namespace Scenarios;
use App\Models\{Booking, Item, Order, Page, Stock};
use Illuminate\Support\Facades\DB;
use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
use TlaPhp\Php\Model;

/** A child, then its parent: both share the lock of the parent and both want to write it. */
#[Scenario(isolation: 'read committed')]
class ChildThenParentRC
{
    public function setUp(): void { Order::create(['total' => 0]); }
    #[Process(times: 2)] public function add(): void { DB::transaction(function () { Item::create(['order_id' => 1, 'price' => 5]); Order::whereKey(1)->increment('total', 5); }); Model::record('done'); }
    #[AtEnd] public function bothDone(): bool { return count(Model::recorded('done')) === 2; }
    #[AtEnd] public function totalIsRight(): bool { return Order::find(1)->total === (int) Item::sum('price'); }
}
/** The parent first: no deadlock. */
#[Scenario(isolation: 'read committed')]
class ParentThenChildRC
{
    public function setUp(): void { Order::create(['total' => 0]); }
    #[Process(times: 2)] public function add(): void { DB::transaction(function () { Order::whereKey(1)->increment('total', 5); Item::create(['order_id' => 1, 'price' => 5]); }); Model::record('done'); }
    #[AtEnd] public function bothDone(): bool { return count(Model::recorded('done')) === 2; }
    #[AtEnd] public function totalIsRight(): bool { return Order::find(1)->total === (int) Item::sum('price'); }
}
/** Locks nothing at read committed; a gap at repeatable read. */
#[Scenario(isolation: 'read committed')]
class BookIfFreeRC
{
    #[Process(times: 2)] public function book(): void { DB::transaction(function () { if (!Booking::where('room', 7)->lockForUpdate()->exists()) { Booking::create(['room' => 7]); } }); Model::record('done'); }
    #[AtEnd] public function atMostOne(): bool { return Booking::count() <= 1; }
    #[AtEnd] public function bothDone(): bool { return count(Model::recorded('done')) === 2; }
}
#[Scenario(isolation: 'read committed')]
class BookWithRetriesRC
{
    #[Process(times: 2)] public function book(): void { DB::transaction(function () { if (!Booking::where('room', 7)->lockForUpdate()->exists()) { Booking::create(['room' => 7]); } }, 5); Model::record('done'); }
    #[AtEnd] public function atMostOne(): bool { return Booking::count() <= 1; }
    #[AtEnd] public function bothDone(): bool { return count(Model::recorded('done')) === 2; }
}
#[Scenario(isolation: 'read committed')]
class VisitInTransactionRC
{
    #[Process(times: 2)] public function visit(): void { DB::transaction(fn () => Page::firstOrCreate(['url' => '/'])->increment('visits')); Model::record('done'); }
    #[AtEnd] public function bothCounted(): bool { return Page::first()->visits === 2; }
    #[AtEnd] public function bothDone(): bool { return count(Model::recorded('done')) === 2; }
}
#[Scenario(isolation: 'read committed')]
class ReadThenVisitRC
{
    #[Process(times: 2)] public function visit(): void { DB::transaction(function () { Page::count(); Page::firstOrCreate(['url' => '/'])->increment('visits'); }); Model::record('done'); }
    #[AtEnd] public function bothDone(): bool { return count(Model::recorded('done')) === 2; }
}
/** UPDATE answers the rows it changed: only one of the two is told that it did it. */
#[Scenario(isolation: 'read committed')]
class MarkOnceRC
{
    public function setUp(): void { Stock::create(['quantity' => 1]); }
    #[Process(times: 2)] public function mark(): void { if (Stock::whereKey(1)->update(['status' => 'sent']) === 1) { Model::record('mail'); } }
    #[AtEnd] public function oneMail(): bool { return count(Model::recorded('mail')) === 1; }
}

/** A child, then its parent: both share the lock of the parent and both want to write it. */
#[Scenario(isolation: 'repeatable read')]
class ChildThenParentRR
{
    public function setUp(): void { Order::create(['total' => 0]); }
    #[Process(times: 2)] public function add(): void { DB::transaction(function () { Item::create(['order_id' => 1, 'price' => 5]); Order::whereKey(1)->increment('total', 5); }); Model::record('done'); }
    #[AtEnd] public function bothDone(): bool { return count(Model::recorded('done')) === 2; }
    #[AtEnd] public function totalIsRight(): bool { return Order::find(1)->total === (int) Item::sum('price'); }
}
/** The parent first: no deadlock. */
#[Scenario(isolation: 'repeatable read')]
class ParentThenChildRR
{
    public function setUp(): void { Order::create(['total' => 0]); }
    #[Process(times: 2)] public function add(): void { DB::transaction(function () { Order::whereKey(1)->increment('total', 5); Item::create(['order_id' => 1, 'price' => 5]); }); Model::record('done'); }
    #[AtEnd] public function bothDone(): bool { return count(Model::recorded('done')) === 2; }
    #[AtEnd] public function totalIsRight(): bool { return Order::find(1)->total === (int) Item::sum('price'); }
}
/** Locks nothing at read committed; a gap at repeatable read. */
#[Scenario(isolation: 'repeatable read')]
class BookIfFreeRR
{
    #[Process(times: 2)] public function book(): void { DB::transaction(function () { if (!Booking::where('room', 7)->lockForUpdate()->exists()) { Booking::create(['room' => 7]); } }); Model::record('done'); }
    #[AtEnd] public function atMostOne(): bool { return Booking::count() <= 1; }
    #[AtEnd] public function bothDone(): bool { return count(Model::recorded('done')) === 2; }
}
#[Scenario(isolation: 'repeatable read')]
class BookWithRetriesRR
{
    #[Process(times: 2)] public function book(): void { DB::transaction(function () { if (!Booking::where('room', 7)->lockForUpdate()->exists()) { Booking::create(['room' => 7]); } }, 5); Model::record('done'); }
    #[AtEnd] public function atMostOne(): bool { return Booking::count() <= 1; }
    #[AtEnd] public function bothDone(): bool { return count(Model::recorded('done')) === 2; }
}
#[Scenario(isolation: 'repeatable read')]
class VisitInTransactionRR
{
    #[Process(times: 2)] public function visit(): void { DB::transaction(fn () => Page::firstOrCreate(['url' => '/'])->increment('visits')); Model::record('done'); }
    #[AtEnd] public function bothCounted(): bool { return Page::first()->visits === 2; }
    #[AtEnd] public function bothDone(): bool { return count(Model::recorded('done')) === 2; }
}
#[Scenario(isolation: 'repeatable read')]
class ReadThenVisitRR
{
    #[Process(times: 2)] public function visit(): void { DB::transaction(function () { Page::count(); Page::firstOrCreate(['url' => '/'])->increment('visits'); }); Model::record('done'); }
    #[AtEnd] public function bothDone(): bool { return count(Model::recorded('done')) === 2; }
}
/** UPDATE answers the rows it changed: only one of the two is told that it did it. */
#[Scenario(isolation: 'repeatable read')]
class MarkOnceRR
{
    public function setUp(): void { Stock::create(['quantity' => 1]); }
    #[Process(times: 2)] public function mark(): void { if (Stock::whereKey(1)->update(['status' => 'sent']) === 1) { Model::record('mail'); } }
    #[AtEnd] public function oneMail(): bool { return count(Model::recorded('mail')) === 1; }
}
