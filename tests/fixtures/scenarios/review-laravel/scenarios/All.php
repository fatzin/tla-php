<?php
namespace Scenarios;
use App\Models\{Account, User, Lead, Post, Doctor};
use App\Services\Bank;
use Illuminate\Support\Facades\Cache;
use TlaPhp\Php\Attribute\{AtEnd, Invariant, Process, Scenario};
use TlaPhp\Php\Model;

/** expected BUG */
#[Scenario]
class Naive
{
    public function setUp(): void { Account::create(['owner' => 'a', 'balance' => 10]); }
    #[Process(times: 2)]
    public function withdraw(Bank $bank): void { if ($bank->naive(1, 7)) { Model::record('paid', 7); } }
    #[Invariant]
    public function noOverdraft(): bool { return array_sum(Model::recorded('paid')) <= 10 && Account::find(1)->balance >= 0; }
}

/** expected BUG */
#[Scenario]
class InTransaction
{
    public function setUp(): void { Account::create(['owner' => 'a', 'balance' => 10]); }
    #[Process(times: 2)]
    public function withdraw(Bank $bank): void { if ($bank->inTransaction(1, 7)) { Model::record('paid', 7); } }
    #[Invariant]
    public function noOverdraft(): bool { return array_sum(Model::recorded('paid')) <= 10 && Account::find(1)->balance >= 0; }
}

/** expected ok */
#[Scenario]
class Locked
{
    public function setUp(): void { Account::create(['owner' => 'a', 'balance' => 10]); }
    #[Process(times: 2)]
    public function withdraw(Bank $bank): void { if ($bank->locked(1, 7)) { Model::record('paid', 7); } }
    #[Invariant]
    public function noOverdraft(): bool { return array_sum(Model::recorded('paid')) <= 10 && Account::find(1)->balance >= 0; }
}

/** expected BUG */
#[Scenario]
class LockedAfterRead
{
    public function setUp(): void { Account::create(['owner' => 'a', 'balance' => 10]); }
    #[Process(times: 2)]
    public function withdraw(Bank $bank): void { if ($bank->lockedAfterRead(Account::find(1), 7)) { Model::record('paid', 7); } }
    #[Invariant]
    public function noOverdraft(): bool { return array_sum(Model::recorded('paid')) <= 10 && Account::find(1)->balance >= 0; }
}

/** expected ok */
#[Scenario]
class Conditional
{
    public function setUp(): void { Account::create(['owner' => 'a', 'balance' => 10]); }
    #[Process(times: 2)]
    public function withdraw(Bank $bank): void { if ($bank->conditional(1, 7)) { Model::record('paid', 7); } }
    #[Invariant]
    public function noOverdraft(): bool { return array_sum(Model::recorded('paid')) <= 10 && Account::find(1)->balance >= 0; }
}

/** expected ok */
#[Scenario]
class Optimistic
{
    public function setUp(): void { Account::create(['owner' => 'a', 'balance' => 10]); }
    #[Process(times: 2)]
    public function withdraw(Bank $bank): void { if ($bank->optimistic(1, 7)) { Model::record('paid', 7); } }
    #[Invariant]
    public function noOverdraft(): bool { return array_sum(Model::recorded('paid')) <= 10 && Account::find(1)->balance >= 0; }
}

/** expected ok: the database ends one of the two */
#[Scenario]
class Transfers
{
    public function setUp(): void { Account::create(['owner' => 'a', 'balance' => 10]); Account::create(['owner' => 'b', 'balance' => 10]); }
    #[Process] public function there(Bank $bank): void { $bank->transfer(1, 2, 5); }
    #[Process] public function back(Bank $bank): void { $bank->transfer(2, 1, 5); }
    #[Invariant] public function total(): bool { return Account::sum('balance') == 20; }
}
/** expected BUG */
#[Scenario]
class Leads
{
    #[Process(times: 2)] public function add(Bank $bank): void { $bank->lead('x@y.z'); }
    #[AtEnd] public function one(): bool { return Lead::count() === 1; }
}
/** expected ok */
#[Scenario]
class Users
{
    #[Process(times: 2)] public function add(Bank $bank): void { $bank->user('x@y.z'); }
    #[AtEnd] public function one(): bool { return User::count() === 1; }
}
/** expected BUG */
#[Scenario]
class Likes
{
    public function setUp(): void { Post::create([]); }
    #[Process(times: 2)] public function like(Bank $bank): void { $bank->like(1); }
    #[AtEnd] public function two(): bool { return Post::find(1)->likes === 2; }
}
/** expected ok */
#[Scenario]
class LikesAtomic extends Likes
{
    #[Process(times: 3)] public function like(Bank $bank): void { $bank->likeAtomic(1); }
    #[AtEnd] public function two(): bool { return Post::find(1)->likes === 3; }
}
/** expected BUG: write skew */
#[Scenario(isolation: 'repeatable read')]
class OnCall
{
    public function setUp(): void { Doctor::create(['on_call' => true]); Doctor::create(['on_call' => true]); }
    #[Process] public function a(Bank $bank): void { $bank->leave(1); }
    #[Process] public function b(Bank $bank): void { $bank->leave(2); }
    #[Invariant] public function someone(): bool { return Doctor::where('on_call', true)->count() >= 1; }
}
/** expected ok */
#[Scenario(isolation: 'serializable')]
class OnCallSerializable extends OnCall { }
/** expected BUG: forgets before it writes */
#[Scenario]
class Stale
{
    public function setUp(): void { Post::create([]); }
    #[Process] public function read(Bank $bank): void { $bank->cached(); }
    #[Process] public function like(Bank $bank): void { $bank->likeForget(); }
    #[AtEnd] public function fresh(): bool { return Cache::get('n', Post::find(1)->likes) === Post::find(1)->likes; }
}
