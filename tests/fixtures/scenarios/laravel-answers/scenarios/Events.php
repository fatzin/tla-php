<?php

namespace Scenarios;

use App\Probe\Events\AfterCommitEvt;
use App\Probe\Events\Evt;
use App\Probe\H;
use App\Probe\Jobs\MiddlewareJob;
use App\Probe\Jobs\PlainJob;
use App\Probe\Jobs\SyncFail;
use App\Probe\Listeners\AfterCommitListener;
use App\Probe\Listeners\AfterCommitPropertyListener;
use App\Probe\Listeners\PlainListener;
use App\Probe\Listeners\StopListener;
use App\Probe\Models\Counter;
use App\Probe\Models\Item;
use App\Probe\Models\Observed;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

// Each check runs in Laravel too; what it answers there is in answers.json.

#[Scenario]
final class P20_SyncFailure
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $r['dispatchSync throws'] = H::t(fn () => SyncFail::dispatchSync());
        $r['log after dispatchSync'] = Model::recorded('log');
        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class P21_AftercommitOutsideAndInside
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $log = [];
        DB::afterCommit(function () use (&$log) {
            $log[] = 'outside';
        });
        $r['outside a transaction runs at once'] = $log;
        DB::transaction(function () use (&$log) {
            DB::afterCommit(function () use (&$log) {
                $log[] = 'inside';
            });
            $log[] = 'body';
        });
        $r['inside runs at the commit'] = $log;
        $log = [];
        DB::beginTransaction();
        DB::afterCommit(function () use (&$log) {
            $log[] = 'manual';
        });
        $log[] = 'before commit';
        DB::commit();
        $r['manual begin and commit'] = $log;

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class P22_RollbackCallbacks
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $log = [];
        try {
            DB::transaction(function () use (&$log) {
                DB::afterCommit(function () use (&$log) {
                    $log[] = 'commit';
                });
                DB::afterRollBack(function () use (&$log) {
                    $log[] = 'rollback';
                });
                throw new \RuntimeException('x');
            });
        } catch (\RuntimeException) {
            $log[] = 'caught';
        }
        $r['a failed transaction'] = $log;
        $log = [];
        DB::transaction(function () use (&$log) {
            try {
                DB::transaction(function () use (&$log) {
                    DB::afterRollBack(function () use (&$log) {
                        $log[] = 'inner rollback';
                    });
                    DB::afterCommit(function () use (&$log) {
                        $log[] = 'inner commit';
                    });
                    throw new \RuntimeException('x');
                });
            } catch (\RuntimeException) {
                $log[] = 'caught';
            }
            DB::afterCommit(function () use (&$log) {
                $log[] = 'outer commit';
            });
            $log[] = 'end';
        });
        $r['inner fails, outer commits'] = $log;
        $log = [];
        try {
            DB::transaction(function () use (&$log) {
                DB::transaction(function () use (&$log) {
                    DB::afterCommit(function () use (&$log) {
                        $log[] = 'inner commit';
                    });
                    DB::afterRollBack(function () use (&$log) {
                        $log[] = 'inner rollback';
                    });
                });
                throw new \RuntimeException('outer fails');
            });
        } catch (\RuntimeException) {
            $log[] = 'caught';
        }
        $r['inner commits, outer fails'] = $log;

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class P23_TransactionAttempts
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $n = 0;
        $r['ordinary exception is not retried'] = H::t(function () use (&$n) {
            return DB::transaction(function () use (&$n) {
                $n++;
                throw new \RuntimeException('boom');
            }, 3);
        });
        $r['attempts used'] = $n;
        $n = 0;
        $r['returns the value of the callback'] = DB::transaction(function () use (&$n) {
            $n++;

            return ['n' => $n];
        }, 3);
        $r['null'] = DB::transaction(fn () => null);

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class P24_TransactionLevels
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $r['start'] = DB::transactionLevel();
        DB::beginTransaction();
        DB::beginTransaction();
        $r['two begun'] = DB::transactionLevel();
        DB::rollBack();
        $r['after rollBack'] = DB::transactionLevel();
        DB::commit();
        $r['after commit'] = DB::transactionLevel();
        DB::commit();
        $r['extra commit'] = DB::transactionLevel();
        DB::rollBack();
        $r['rollBack at level 0'] = DB::transactionLevel();
        $r['closure that rolls back by hand'] = H::t(fn () => DB::transaction(function () {
            Counter::create(['name' => 'by hand']);
            DB::rollBack();

            return 'returned';
        }));
        $r['level after'] = DB::transactionLevel();
        $r['row after'] = Counter::count();
        $r['nested levels seen inside'] = DB::transaction(function () {
            $a = DB::transactionLevel();
            $b = DB::transaction(fn () => DB::transactionLevel());
            $c = H::t(fn () => DB::transaction(function () {
                throw new \LogicException('x');
            }));

            return [$a, $b, $c, DB::transactionLevel()];
        });

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class P25_RollbackData
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        H::t(fn () => DB::transaction(function () {
            Counter::create(['name' => 'a']);
            throw new \RuntimeException('x');
        }));
        $r['rows after a failed transaction'] = Counter::count();
        DB::beginTransaction();
        Counter::create(['name' => 'b']);
        $r['visible inside'] = Counter::count();
        DB::rollBack();
        $r['after rollBack'] = Counter::count();
        $r['auto increment after rollback'] = Counter::create(['name' => 'c'])->id;
        DB::transaction(function () {
            Counter::create(['name' => 'd']);
            try {
                DB::transaction(function () {
                    Counter::create(['name' => 'e']);
                    throw new \RuntimeException('inner');
                });
            } catch (\RuntimeException) {
            }
            Counter::create(['name' => 'f']);
        });
        $r['names after savepoint'] = Counter::orderBy('id')->pluck('name')->all();
        $r['ids'] = Counter::orderBy('id')->pluck('id')->all();

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class P30_EventsOrder
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $mark = 0;
        $take = function () use (&$mark) {
            $all = Model::recorded('ev');
            $new = array_slice($all, $mark);
            $mark = count($all);

            return $new;
        };
        $a = Item::create(['name' => 'a']);
        $r['create'] = $take();
        $a->update(['qty' => 5]);
        $r['update'] = $take();
        $a->update(['qty' => 5]);
        $r['update with nothing changed'] = $take();
        $a->save();
        $r['save with nothing changed'] = $take();
        $a->qty = 6;
        $a->saveQuietly();
        $r['saveQuietly'] = $take();
        Item::where('name', 'a')->update(['qty' => 7]);
        $r['builder update'] = $take();
        Item::find($a->id);
        $r['find'] = $take();
        Item::where('name', 'a')->first();
        $r['first'] = $take();
        Item::all();
        $r['all'] = $take();
        Item::where('name', 'a')->value('qty');
        $r['value'] = $take();
        Item::where('name', 'a')->pluck('qty');
        $r['pluck'] = $take();
        Item::where('name', 'a')->count();
        $r['count'] = $take();
        $a->fresh();
        $r['fresh'] = $take();
        $a->refresh();
        $r['refresh'] = $take();
        $a->touch();
        $r['touch'] = $take();
        $a->increment('qty');
        $r['increment'] = $take();
        $a->delete();
        $r['delete'] = $take();
        $r['delete again'] = H::t(fn () => $a->delete());
        $r['delete again events'] = $take();
        $b = Item::create(['name' => 'b']);
        $take();
        Item::destroy($b->id);
        $r['destroy'] = $take();
        $c = Item::create(['name' => 'c']);
        $take();
        Item::where('name', 'c')->delete();
        $r['builder delete'] = $take();
        $r['events of withoutEvents'] = H::t(function () use ($take) {
            \Illuminate\Database\Eloquent\Model::withoutEvents(fn () => Item::create(['name' => 'quiet']));

            return $take();
        });
        $d = Item::make(['name' => 'd']);
        $r['make'] = $take();
        $d->save();
        $r['save of a made one'] = $take();
        $e = Item::firstOrCreate(['name' => 'e']);
        $r['firstOrCreate new'] = $take();
        Item::firstOrCreate(['name' => 'e']);
        $r['firstOrCreate found'] = $take();

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class P31_EventsHalting
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $mark = 0;
        $take = function () use (&$mark) {
            $all = Model::recorded('ev');
            $new = array_slice($all, $mark);
            $mark = count($all);

            return $new;
        };
        $x = new \App\Probe\Models\Haltable(['name' => 'nosave']);
        $r['saving false: save()'] = $x->save();
        $r['saving false: exists'] = $x->exists;
        $r['saving false: events'] = $take();
        $x = new \App\Probe\Models\Haltable(['name' => 'nocreate']);
        $r['creating false: save()'] = $x->save();
        $r['creating false: events'] = $take();
        $x = new \App\Probe\Models\Haltable(['name' => 'ok']);
        $r['created returns false: save()'] = $x->save();
        $r['created returns false: events'] = $take();
        $r['created returns false: exists'] = $x->exists;
        $x->name = 'noupdate';
        $r['updating false: save()'] = $x->save();
        $r['updating false: events'] = $take();
        $r['updating false: dirty after'] = $x->isDirty('name');
        $r['updating false: row'] = DB::table('items')->value('name');
        $x->name = 'nodelete';
        $x->saveQuietly();
        $take();
        $r['deleting false: delete()'] = $x->delete();
        $r['deleting false: events'] = $take();
        $r['deleting false: exists'] = $x->exists;
        $r['deleting false: rows'] = DB::table('items')->count();
        $r['create() with halted creating'] = \App\Probe\Models\Haltable::create(['name' => 'nocreate'])->exists;

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class P32_UpdateOrCreate
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $mark = 0;
        $take = function () use (&$mark) {
            $all = Model::recorded('ev');
            $new = array_slice($all, $mark);
            $mark = count($all);

            return $new;
        };
        $a = Item::updateOrCreate(['code' => 'A'], ['name' => 'first', 'qty' => 1]);
        $r['create: recent, exists, qty'] = [$a->wasRecentlyCreated, $a->exists, $a->qty, $a->id];
        $r['create: events'] = $take();
        $b = Item::updateOrCreate(['code' => 'A'], ['name' => 'first', 'qty' => 1]);
        $r['same values: recent, changed'] = [$b->wasRecentlyCreated, $b->wasChanged(), $b->id];
        $r['same values: events'] = $take();
        $c = Item::updateOrCreate(['code' => 'A'], ['qty' => 2]);
        $r['changed: recent, changed qty, name'] = [$c->wasRecentlyCreated, $c->wasChanged('qty'), $c->wasChanged('name'), $c->name, $c->qty];
        $r['changed: events'] = $take();
        $r['rows'] = Item::count();
        $r['without the name the table needs'] = H::t(fn () => Item::updateOrCreate(['code' => 'D2'])->exists);
        $e = Item::firstOrCreate(['code' => 'E'], ['name' => 'e']);
        $r['firstOrCreate: recent'] = [$e->wasRecentlyCreated, $e->name];
        $take();
        $f = Item::firstOrCreate(['code' => 'E'], ['name' => 'other']);
        $r['firstOrCreate again: recent, name'] = [$f->wasRecentlyCreated, $f->name];
        $r['firstOrCreate again: events'] = $take();
        $g = Item::firstOrNew(['code' => 'G'], ['name' => 'g']);
        $r['firstOrNew: exists, rows'] = [$g->exists, Item::count()];
        $take();
        $h = Item::createOrFirst(['code' => 'E'], ['name' => 'x']);
        $r['createOrFirst on existing: recent, name'] = [$h->wasRecentlyCreated, $h->name];
        $r['createOrFirst on existing: events'] = $take();
        $r['updateOrCreate returns'] = get_class(Item::updateOrCreate(['code' => 'Z'], ['name' => 'z']));
        $r['updateOrInsert new'] = DB::table('counters')->updateOrInsert(['name' => 'u'], ['n' => 1]);
        $r['updateOrInsert unchanged'] = DB::table('counters')->updateOrInsert(['name' => 'u'], ['n' => 1]);
        $r['updateOrInsert changed'] = DB::table('counters')->updateOrInsert(['name' => 'u'], ['n' => 2]);
        $r['updateOrInsert no values'] = DB::table('counters')->updateOrInsert(['name' => 'u']);

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class P33_UpsertAndInsertReturns
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $r['insert returns'] = DB::table('counters')->insert(['name' => 'a', 'n' => 1]);
        $r['insert several'] = DB::table('counters')->insert([['name' => 'b', 'n' => 1], ['name' => 'c', 'n' => 1]]);
        $r['insert nothing'] = DB::table('counters')->insert([]);
        $r['insertGetId'] = DB::table('counters')->insertGetId(['name' => 'd', 'n' => 1]);
        $r['insertOrIgnore new, again'] = [DB::table('counters')->insertOrIgnore(['name' => 'e', 'n' => 1]), DB::table('counters')->insertOrIgnore(['name' => 'e', 'n' => 1])];
        $r['upsert two new'] = DB::table('counters')->upsert([['name' => 'u1', 'n' => 1], ['name' => 'u2', 'n' => 1]], ['name'], ['n']);
        $r['upsert one changed, one same'] = DB::table('counters')->upsert([['name' => 'u1', 'n' => 5], ['name' => 'u2', 'n' => 1]], ['name'], ['n']);
        $r['upsert nothing changed'] = DB::table('counters')->upsert([['name' => 'u1', 'n' => 5], ['name' => 'u2', 'n' => 1]], ['name'], ['n']);
        $r['upsert one new, one changed'] = DB::table('counters')->upsert([['name' => 'u3', 'n' => 1], ['name' => 'u2', 'n' => 9]], ['name'], ['n']);
        $r['upsert empty'] = DB::table('counters')->upsert([], ['name'], ['n']);
        $r['upsert, update all columns'] = DB::table('counters')->upsert([['name' => 'u1', 'n' => 6]], ['name']);
        $r['values'] = DB::table('counters')->where('name', 'like', 'u%')->orderBy('name')->pluck('n', 'name')->all();
        $r['Eloquent upsert returns'] = Counter::upsert([['name' => 'm1', 'n' => 1]], ['name'], ['n']);
        $m = Counter::where('name', 'm1')->first();
        $r['Eloquent upsert sets created_at/updated_at'] = [$m->created_at !== null, $m->updated_at !== null];
        $r['insertUsing/insert with unknown column'] = H::t(fn () => DB::table('counters')->insert(['name' => 'zz', 'nope' => 1]));

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class P34_IncrementReturns
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $mark = 0;
        $take = function () use (&$mark) {
            $all = Model::recorded('ev');
            $new = array_slice($all, $mark);
            $mark = count($all);

            return $new;
        };
        $i = Item::create(['name' => 'inc', 'qty' => 5]);
        $take();
        Model::passTime(5);
        $r['model increment returns'] = $i->increment('qty', 3);
        $r['in memory'] = [$i->qty, $i->isDirty(), $i->isDirty('qty'), $i->wasChanged('qty')];
        $r['events'] = $take();
        $r['row'] = DB::table('items')->where('id', $i->id)->value('qty');
        $r['updated_at in the row, seconds after the start'] = Carbon::parse(DB::table('items')->where('id', $i->id)->value('updated_at'))->getTimestamp() - 1767225600;
        $r['builder increment'] = Item::where('name', 'inc')->increment('qty');
        $r['no rows'] = Item::where('name', 'none')->increment('qty');
        $r['decrement with extra'] = $i->decrement('qty', 1, ['name' => 'renamed']);
        $r['extra in memory: name, dirty name'] = [$i->name, $i->isDirty('name'), $i->wasChanged('name')];
        $r['extra in row'] = DB::table('items')->where('id', $i->id)->value('name');
        $r['query builder increment with extra'] = DB::table('items')->where('id', $i->id)->increment('qty', 2, ['code' => 'c1']);
        $r['non numeric amount'] = H::t(fn () => DB::table('items')->increment('qty', 'a'));
        $r['model increment of a missing row'] = H::t(function () {
            $m = Item::create(['name' => 'ghost', 'qty' => 1]);
            DB::table('items')->where('id', $m->id)->delete();

            return $m->increment('qty');
        });
        $r['model increment events when new'] = H::t(fn () => (new Item(['name' => 'new']))->increment('qty'));
        $r['float amount'] = DB::table('items')->where('id', $i->id)->increment('qty', 1.5);
        $r['qty after float'] = DB::table('items')->where('id', $i->id)->value('qty');

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class P35_UpdateAndDeleteReturns
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $i = Item::create(['name' => 'u', 'qty' => 1]);
        Item::create(['name' => 'v', 'qty' => 1]);
        $r['builder update, same value'] = Item::where('name', 'u')->update(['qty' => 1]);
        $r['builder update, new value'] = Item::where('name', 'u')->update(['qty' => 2]);
        $r['builder update, two rows'] = Item::query()->update(['qty' => 3]);
        $r['query builder update, same'] = DB::table('items')->update(['qty' => 3]);
        $r['model update returns'] = $i->update(['qty' => 4]);
        $r['model update without changes'] = $i->update(['qty' => 4]);
        $r['model update of a new model'] = (new Item(['name' => 'n']))->update(['qty' => 1]);
        $r['model save returns'] = $i->save();
        $r['model delete returns'] = Item::create(['name' => 'del'])->delete();
        $r['builder delete count'] = Item::where('name', 'v')->delete();
        $r['builder delete none'] = Item::where('name', 'v')->delete();
        $r['destroy count'] = Item::destroy(Item::pluck('id')->all());
        $r['destroy nothing'] = Item::destroy([]);
        $r['destroy missing'] = Item::destroy(999);
        $r['truncate-like delete returns'] = DB::table('items')->delete();
        $r['DB::update raw'] = DB::update('update counters set n = 1 where name = ?', ['nothing']);
        $r['DB::delete raw'] = DB::delete('delete from counters where name = ?', ['nothing']);
        $r['DB::statement'] = DB::statement('select 1');
        $r['DB::insert raw'] = DB::insert('insert into counters (name, n) values (?, ?)', ['raw', 1]);
        $r['DB::affectingStatement'] = DB::affectingStatement('update counters set n = 2 where name = ?', ['raw']);
        $r['DB::affectingStatement same'] = DB::affectingStatement('update counters set n = 2 where name = ?', ['raw']);

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class P44_QueueFacade
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $r['push'] = H::t(function () {
            \Illuminate\Support\Facades\Queue::push(new PlainJob());

            return count(Model::waiting());
        });
        $r['later'] = H::t(function () {
            \Illuminate\Support\Facades\Queue::later(10, new PlainJob());

            return count(Model::waiting());
        });

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class P45_DispatchSyncWithMiddleware
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $r['dispatchSync'] = H::t(fn () => MiddlewareJob::dispatchSync());
        $r['log'] = Model::recorded('log');

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class P46_DispatchReturns
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $r['dispatchSync value'] = H::t(fn () => PlainJob::dispatchSync());
        $r['dispatchIf false'] = H::t(fn () => get_class(PlainJob::dispatchIf(false)));
        $r['Bus::dispatchSync'] = H::t(fn () => Bus::dispatchSync(new PlainJob()));
        $r['dispatch_sync'] = H::t(fn () => dispatch_sync(new PlainJob()));
        $r['waiting'] = Model::waiting();
        $r['log'] = Model::recorded('log');

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class P48_EventDispatchResults
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        Event::listen(Evt::class, PlainListener::class);
        $r['dispatch returns'] = Event::dispatch(new Evt('a'));
        $r['no listeners'] = Event::dispatch(new \App\Probe\Events\Nothing());
        $r['string event'] = Event::dispatch('thing', ['x']);
        Event::listen('thing', fn ($x) => 'result:' . $x);
        $r['string event with a listener'] = Event::dispatch('thing', ['x']);
        $r['event()'] = event('thing', ['y']);
        Event::listen(Evt::class, StopListener::class);
        Event::listen(Evt::class, PlainListener::class);
        Model::record('log', '--');
        $r['a listener returning false stops the rest'] = Event::dispatch(new Evt('b'));
        $r['log'] = Model::recorded('log');
        Event::listen('wild.*', fn ($name, $payload) => Model::record('log', 'wild ' . $name));
        Event::dispatch('wild.card', [1]);
        $r['wildcard'] = array_slice(Model::recorded('log'), -1);
        Event::forget('thing');
        $r['after forget'] = Event::dispatch('thing', ['x']);

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class P48B_EventUntil
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        Event::listen('thing', fn ($x) => 'result:' . $x);

        return ['until' => Event::until('thing', ['z'])];
        })();
        H::answer($r);
    }
}

#[Scenario]
final class P48C_EventHasListeners
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        Event::listen('thing', fn ($x) => 'result:' . $x);

        return ['hasListeners' => [Event::hasListeners('thing'), Event::hasListeners('nothing')]];
        })();
        H::answer($r);
    }
}

#[Scenario]
final class P49_ObserversAfterCommit
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $mark = 0;
        $take = function () use (&$mark) {
            $all = Model::recorded('ev');
            $new = array_slice($all, $mark);
            $mark = count($all);

            return $new;
        };
        Observed::create(['name' => 'o1']);
        $r['outside a transaction'] = $take();
        DB::transaction(function () use (&$r, $take) {
            Observed::create(['name' => 'o2']);
            $r['inside, before the commit'] = $take();
        });
        $r['after the commit'] = $take();
        try {
            DB::transaction(function () {
                Observed::create(['name' => 'o3']);
                throw new \RuntimeException('x');
            });
        } catch (\RuntimeException) {
        }
        $r['after a rollback'] = $take();

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class P50_EventAfterCommit
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        Event::listen(AfterCommitEvt::class, function (AfterCommitEvt $e) {
            Model::record('log', 'event heard: ' . $e->name);
        });
        $r['outside a transaction'] = H::t(function () {
            Event::dispatch(new AfterCommitEvt('outside'));

            return Model::recorded('log');
        });
        DB::transaction(function () use (&$r) {
            Event::dispatch(new AfterCommitEvt('inside'));
            $r['inside, before the commit'] = Model::recorded('log');
        });
        $r['after the commit'] = Model::recorded('log');
        try {
            DB::transaction(function () {
                Event::dispatch(new AfterCommitEvt('rolled back'));
                throw new \RuntimeException('x');
            });
        } catch (\RuntimeException) {
        }
        $r['after a rollback'] = Model::recorded('log');
        $r['dispatch returns inside a transaction'] = DB::transaction(fn () => Event::dispatch(new AfterCommitEvt('ret')));

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class P51_ListenerAfterCommit
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        Event::listen(Evt::class, AfterCommitListener::class);
        Event::listen(Evt::class, AfterCommitPropertyListener::class);
        Event::listen(Evt::class, function (Evt $e) {
            Model::record('log', 'plain closure: ' . $e->name);
        });
        DB::transaction(function () use (&$r) {
            Event::dispatch(new Evt('inside'));
            $r['inside, before the commit'] = Model::recorded('log');
        });
        $r['after the commit'] = Model::recorded('log');
        try {
            DB::transaction(function () {
                Event::dispatch(new Evt('rolled back'));
                throw new \RuntimeException('x');
            });
        } catch (\RuntimeException) {
        }
        $r['after a rollback'] = Model::recorded('log');

        return $r;
        })();
        H::answer($r);
    }
}
