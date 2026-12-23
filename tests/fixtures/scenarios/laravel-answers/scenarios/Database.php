<?php

namespace Scenarios;

use App\Probe\H;
use App\Probe\Jobs\AfterCommitIface;
use App\Probe\Jobs\AfterCommitProp;
use App\Probe\Jobs\PlainJob;
use App\Probe\Jobs\UniqueFor;
use App\Probe\Jobs\UniqueJob;
use App\Probe\Models\Child;
use App\Probe\Models\Item;
use App\Probe\Models\Label;
use App\Probe\Models\SoftItem;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

// Each check runs in Laravel too; what it answers there is in answers.json.

#[Scenario]
final class E01_MassAssignment
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $r['guarded [] with a key starting with _'] = H::t(function () {
            $a = Item::create(['name' => 'a', '_token' => 'abc']);

            return [$a->exists, $a->getAttributes()['name'] ?? null, array_key_exists('_token', $a->getAttributes())];
        });
        $b = H::t(fn () => Item::create(['name' => 'b', 'meta.x' => 1])->exists);
        $r['guarded [] with a dotted key'] = $b;
        $c = H::t(fn () => \App\Probe\Models\Partly::create(['name' => 'c', 'qty' => 9, 'bogus' => 1])->qty);
        $r['guarded [qty]: qty and an unknown column'] = $c;
        $r['guarded [qty]: row'] = DB::table('items')->where('name', 'c')->value('qty');
        $r['fillable: code dropped'] = H::t(function () {
            $d = \App\Probe\Models\Plain::create(['name' => 'd', 'qty' => 2, 'code' => 'X']);

            return [$d->code, DB::table('items')->where('name', 'd')->value('code')];
        });
        $r['isFillable'] = [(new Item())->isFillable('anything'), (new \App\Probe\Models\Plain())->isFillable('code'), (new \App\Probe\Models\Plain())->isFillable('name'), (new \App\Probe\Models\Partly())->isFillable('qty'), (new \App\Probe\Models\Partly())->isFillable('other')];
        $r['forceFill keeps a guarded one'] = (new \App\Probe\Models\Partly())->forceFill(['qty' => 5])->qty;
        $r['fill returns the model'] = get_class((new Item())->fill(['name' => 'x']));
        $r['unguarded'] = \Illuminate\Database\Eloquent\Model::unguarded(fn () => (new \App\Probe\Models\Partly(['qty' => 3]))->qty);
        $r['getFillable'] = (new \App\Probe\Models\Plain())->getFillable();
        $r['totally guarded model'] = H::t(fn () => (new \App\Probe\Models\Totally(['name' => 'x']))->name);

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class E02_CastsRoundTrip
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $i = Item::create(['name' => 'c', 'qty' => '12', 'price' => 1.005, 'meta' => ['zz' => 1, 'a' => 2, 'bb' => [3, 4]], 'active' => 0]);
        $r['after create: qty, price, active'] = [$i->qty, $i->price, $i->active];
        $f = $i->fresh();
        $r['fresh: qty, price, active'] = [$f->qty, $f->price, $f->active];
        $r['meta keys order after a round trip through MySQL JSON'] = array_keys($f->meta);
        $r['raw meta'] = DB::table('items')->where('id', $i->id)->value('meta');
        $r['raw price, active, qty types'] = [gettype(DB::table('items')->where('id', $i->id)->value('price')), gettype(DB::table('items')->where('id', $i->id)->value('active')), gettype(DB::table('items')->where('id', $i->id)->value('qty'))];
        $r['unicode in json'] = H::t(function () use ($i) {
            $i->meta = ['x' => 'ça', 'u' => 'a/b'];
            $i->save();

            return DB::table('items')->where('id', $i->id)->value('meta');
        });
        $r['meta after unicode'] = Item::find($i->id)->meta;
        $r['same array assigned again: dirty?'] = H::t(function () use ($i) {
            $x = Item::find($i->id);
            $x->meta = $x->meta;

            return $x->isDirty('meta');
        });
        $r['an equal array assigned again: dirty?'] = H::t(function () use ($i) {
            $x = Item::find($i->id);
            $x->meta = ['x' => 'ça', 'u' => 'a/b'];

            return $x->isDirty('meta');
        });
        $r['events of a save of an equal array'] = H::t(function () use ($i) {
            $x = Item::find($i->id);
            $before = count(Model::recorded('ev'));
            $x->meta = ['u' => 'a/b', 'x' => 'ça'];
            $x->save();

            return array_slice(Model::recorded('ev'), $before);
        });
        $r['null meta'] = Item::create(['name' => 'n'])->fresh()->meta;
        $r['float to int column'] = H::t(fn () => Item::create(['name' => 'fl', 'qty' => 5.7])->fresh()->qty);
        $r['string to int column'] = H::t(fn () => Item::create(['name' => 'st', 'qty' => '12abc'])->fresh()->qty);
        $r['out of range int'] = H::t(fn () => Item::create(['name' => 'big', 'qty' => 2147483648])->fresh()->qty);
        $r['too long name'] = H::t(fn () => Item::create(['name' => str_repeat('x', 300)])->exists);
        $r['decimal overflow'] = H::t(fn () => Item::create(['name' => 'dec', 'price' => 1234567.891])->fresh()->price);
        $r['decimal rounding'] = H::t(fn () => Item::create(['name' => 'dr', 'price' => 2.675])->fresh()->price);
        $r['null name'] = H::t(fn () => Item::create(['name' => null])->exists);
        $r['seen_at'] = H::t(function () {
            $x = Item::create(['name' => 's', 'seen_at' => '2026-03-04 05:06:07']);

            return [get_class($x->seen_at), $x->fresh()->seen_at->toIso8601String(), $x->seen_at->format('c')];
        });

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class E03_DirtyTracking
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $i = Item::create(['name' => 'd', 'qty' => 5, 'price' => 12.5, 'active' => true]);
        $x = Item::find($i->id);
        $x->qty = '5';
        $r['qty "5" over 5'] = $x->isDirty('qty');
        $x->qty = 5.0;
        $r['qty 5.0 over 5'] = $x->isDirty('qty');
        $x->price = 12.5;
        $r['price 12.5 over "12.50"'] = $x->isDirty('price');
        $x->price = '12.500';
        $r['price "12.500" over "12.50"'] = $x->isDirty('price');
        $x->active = 1;
        $r['active 1 over 1'] = $x->isDirty('active');
        $x->active = true;
        $r['active true over 1'] = $x->isDirty('active');
        $x->active = 'true';
        $r['active "true" over 1'] = $x->isDirty('active');
        $x->name = 'd';
        $r['same name'] = $x->isDirty();
        $x->name = null;
        $x->name = 'd';
        $r['null then back'] = $x->isDirty();
        $x->qty = 6;
        $r['getDirty'] = $x->getDirty();
        $x->save();
        $r['after save: dirty, changes, wasChanged'] = [$x->isDirty(), array_keys($x->getChanges()), $x->wasChanged('qty'), $x->wasChanged('name')];
        $x->save();
        $r['second save: changes'] = [array_keys($x->getChanges()), $x->wasChanged()];
        $x->qty = 7;
        $r['original'] = [$x->getOriginal('qty'), $x->getRawOriginal('qty')];
        $r['isClean'] = [$x->isClean('name'), $x->isClean('qty'), $x->isClean()];
        $x->syncOriginal();
        $r['after syncOriginal'] = $x->isDirty();
        $y = new Item(['name' => 'new']);
        $r['new model: dirty keys'] = array_keys($y->getDirty());
        $r['only'] = $x->only(['name', 'qty']);

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class E04_AggregatesAndTypes
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        Item::create(['name' => 'a', 'qty' => 2, 'price' => 1.5, 'active' => true]);
        Item::create(['name' => 'b', 'qty' => 3, 'price' => 2.25, 'active' => false]);
        $r['count'] = Item::count();
        $r['sum int'] = Item::sum('qty');
        $r['sum decimal'] = Item::sum('price');
        $r['avg int'] = Item::avg('qty');
        $r['avg decimal'] = Item::avg('price');
        $r['max int'] = Item::max('qty');
        $r['max decimal'] = Item::max('price');
        $r['min name'] = Item::min('name');
        $r['sum of nothing'] = Item::where('name', 'zz')->sum('qty');
        $r['avg of nothing'] = Item::where('name', 'zz')->avg('qty');
        $r['max of nothing'] = Item::where('name', 'zz')->max('qty');
        $r['count of nothing'] = Item::where('name', 'zz')->count();
        $r['query builder sum'] = DB::table('items')->sum('qty');
        $r['query builder avg'] = DB::table('items')->avg('qty');
        $r['query builder max'] = DB::table('items')->max('qty');
        $r['exists'] = [Item::where('name', 'a')->exists(), Item::where('name', 'zz')->doesntExist()];
        $first = DB::table('items')->orderBy('id')->first();
        $r['row types'] = ['id' => gettype($first->id), 'qty' => gettype($first->qty), 'price' => gettype($first->price), 'active' => gettype($first->active), 'meta' => gettype($first->meta), 'seen_at' => gettype($first->seen_at), 'created_at' => gettype($first->created_at)];
        $r['row as json'] = json_encode($first->price) . json_encode($first->active);
        $r['value types'] = [gettype(DB::table('items')->value('qty')), gettype(DB::table('items')->value('price'))];
        $r['pluck keyed'] = DB::table('items')->pluck('qty', 'name')->all();
        $r['scalar'] = [DB::scalar('select count(*) from items'), DB::scalar('select 1.5'), DB::scalar("select 'a'"), DB::scalar('select null')];
        $r['select returns objects of ints'] = DB::select('select qty, price, active from items where name = ?', ['a']);
        $r['selectOne none'] = DB::selectOne('select * from items where name = ?', ['zz']);
        $r['Eloquent aggregate on a cast'] = [Item::sum('price'), Item::max('seen_at')];
        $r['model attributes'] = Item::where('name', 'a')->first()->toArray()['price'] ?? null;
        $r['toArray of dates and booleans'] = array_intersect_key(Item::where('name', 'b')->first()->toArray(), array_flip(['active', 'price', 'qty', 'meta', 'seen_at', 'created_at']));
        $r['toJson'] = Item::where('name', 'a')->first()->only(['name', 'qty']);
        $r['count with column'] = Item::count('seen_at');
        $r['whereIn empty'] = Item::whereIn('name', [])->count();
        $r['whereNotIn empty'] = Item::whereNotIn('name', [])->count();
        $r['where null value'] = Item::where('seen_at', null)->count();
        $r['where <> null'] = Item::where('seen_at', '<>', null)->count();
        $r['orderBy then first'] = Item::orderByDesc('qty')->first()->name;
        $r['latest without created_at tie'] = Item::latest()->first()->name;
        $r['find with string id'] = [Item::find('1')->name, Item::find([1, 2])->count(), Item::find([])->count()];
        $r['findMany order'] = Item::findMany([2, 1])->pluck('name')->all();

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class E05_NotFoundAndSole
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        Item::create(['name' => 'a']);
        Item::create(['name' => 'a']);
        $r['findOrFail one'] = H::m(fn () => Item::findOrFail(99));
        $r['findOrFail some'] = H::m(fn () => Item::findOrFail([1, 99, 98]));
        $r['firstOrFail'] = H::m(fn () => Item::where('name', 'zz')->firstOrFail());
        $r['sole none'] = H::t(fn () => Item::where('name', 'zz')->sole());
        $r['sole none message'] = H::m(fn () => Item::where('name', 'zz')->sole());
        $r['sole many'] = H::t(fn () => Item::where('name', 'a')->sole());
        $r['sole many message'] = H::m(fn () => Item::where('name', 'a')->sole());
        $r['exception ids'] = H::t(function () {
            try {
                Item::findOrFail([1, 99]);
            } catch (ModelNotFoundException $e) {
                return [$e->getModel(), $e->getIds()];
            }
        });
        $r['query builder firstOrFail'] = H::t(fn () => DB::table('items')->where('name', 'zz')->firstOrFail());
        $r['query builder sole'] = H::m(fn () => DB::table('items')->where('name', 'a')->sole());
        $r['find null'] = [Item::find(null), H::t(fn () => Item::findOrFail(null))];
        $r['refresh of a deleted model'] = H::t(function () {
            $x = Item::create(['name' => 'gone']);
            DB::table('items')->where('id', $x->id)->delete();

            return $x->refresh()->name;
        });
        $r['fresh of a deleted model'] = H::t(function () {
            $x = Item::create(['name' => 'gone2']);
            DB::table('items')->where('id', $x->id)->delete();

            return $x->fresh();
        });

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class E06_Chunking
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
            Item::create(['name' => $name]);
        }
        $r['query builder chunk without orderBy'] = H::t(function () {
            $seen = [];
            DB::table('items')->chunk(2, function ($rows) use (&$seen) {
                $seen[] = $rows->count();
            });

            return $seen;
        });
        $r['Eloquent chunk'] = H::t(function () {
            $seen = [];
            Item::chunk(2, function ($rows) use (&$seen) {
                $seen[] = $rows->pluck('name')->all();
            });

            return $seen;
        });
        $r['chunk stopping with false'] = H::t(function () {
            $seen = [];
            $result = Item::chunk(2, function ($rows) use (&$seen) {
                $seen[] = $rows->count();

                return false;
            });

            return [$seen, $result];
        });
        $r['chunkById while deleting'] = H::t(function () {
            $seen = [];
            Item::chunkById(2, function ($rows) use (&$seen) {
                $seen[] = $rows->pluck('name')->all();
                foreach ($rows as $row) {
                    $row->delete();
                }
            });

            return [$seen, Item::count()];
        });
        $r['chunk while updating the filtered column'] = H::t(function () {
            foreach (['p', 'q', 'r', 'o'] as $name) {
                Item::create(['name' => $name, 'qty' => 1]);
            }
            $seen = 0;
            Item::where('qty', 1)->chunk(2, function ($rows) use (&$seen) {
                foreach ($rows as $row) {
                    $row->update(['qty' => 2]);
                    $seen++;
                }
            });

            return $seen;
        });
        $r['each'] = H::t(function () {
            Item::query()->delete();
            Item::create(['name' => 'x']);
            Item::create(['name' => 'y']);
            $names = [];
            Item::query()->each(function ($item) use (&$names) {
                $names[] = $item->name;
            }, 1);

            return $names;
        });
        $r['cursor'] = H::t(fn () => Item::cursor()->count());
        $r['lazy'] = H::t(fn () => Item::lazy(1)->count());

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class E07_RelationsPivot
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $i = Item::create(['name' => 'i']);
        $l1 = Label::create(['name' => 'l1']);
        $l2 = Label::create(['name' => 'l2']);
        $l3 = Label::create(['name' => 'l3']);
        $r['attach returns'] = $i->labels()->attach($l1->id, ['rank' => 1]);
        $r['toggle'] = $i->labels()->toggle([$l1->id, $l2->id]);
        $r['sync with strings'] = $i->labels()->sync(['1', '3']);
        $r['sync with attributes'] = $i->labels()->sync([1 => ['rank' => 5], 3 => ['rank' => 0]]);
        $r['sync again: nothing changed'] = $i->labels()->sync([1 => ['rank' => 5], 3 => ['rank' => 0]]);
        $r['syncWithoutDetaching'] = $i->labels()->syncWithoutDetaching([2]);
        $r['updateExistingPivot'] = $i->labels()->updateExistingPivot(1, ['rank' => 9]);
        $r['updateExistingPivot same'] = $i->labels()->updateExistingPivot(1, ['rank' => 9]);
        $r['pivot rank type'] = gettype($i->labels()->first()->pivot->rank);
        $r['pivot class'] = get_class($i->labels()->first()->pivot);
        $r['detach one'] = $i->labels()->detach(2);
        $r['detach all'] = $i->labels()->detach();
        $r['detach nothing'] = $i->labels()->detach();
        $r['attach twice'] = H::t(function () use ($i) {
            $i->labels()->attach(1);
            $i->labels()->attach(1);
        });
        $r['attach a model and a collection'] = H::t(function () use ($i) {
            $i->labels()->detach();
            $i->labels()->attach(Label::find(1));
            $i->labels()->attach(Label::whereIn('id', [2, 3])->get());

            return $i->labels()->count();
        });
        $r['sync returns ids as ints'] = array_map(fn ($ids) => array_map('gettype', $ids), $i->labels()->sync(['1']));
        $r['withCount'] = Item::withCount('labels')->first()->labels_count;
        $r['withSum'] = H::t(fn () => [Item::withSum('children', 'id')->first()->children_sum_id, Item::withMax('children', 'id')->first()->children_max_id]);
        $r['has'] = [Item::has('labels')->count(), Item::has('labels', '>', 3)->count(), Item::doesntHave('labels')->count()];
        $r['load'] = H::t(fn () => $i->fresh()->load('labels')->labels->pluck('name')->all());
        $r['create through the relation'] = H::t(function () use ($i) {
            $c = $i->children()->create(['name' => 'kid']);

            return [$c->item_id === $i->id, $i->children()->count(), get_class($i->children), $i->children->count()];
        });
        $r['saveMany and createMany'] = H::t(function () use ($i) {
            $saved = $i->children()->saveMany([new Child(['name' => 's1']), new Child(['name' => 's2'])]);
            $created = $i->children()->createMany([['name' => 'c1'], ['name' => 'c2']]);

            return [count($saved), get_class($created), $created->count(), $i->children()->count()];
        });
        $r['belongsTo of a missing key'] = H::t(fn () => (new Child())->item);
        $r['cascade'] = H::t(function () use ($i) {
            $i->delete();

            return Child::count();
        });

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class E08_Touches
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $i = Item::create(['name' => 'owner']);
        $mark = count(Model::recorded('ev'));
        Model::passTime(30);
        $c = Child::create(['item_id' => $i->id, 'name' => 'kid']);
        $r['owner updated_at moved by create'] = Carbon::parse(DB::table('items')->where('id', $i->id)->value('updated_at'))->getTimestamp() - 1767225600;
        $r['events of the owner'] = array_slice(Model::recorded('ev'), $mark);
        $mark = count(Model::recorded('ev'));
        Model::passTime(30);
        $c->name = 'renamed';
        $c->save();
        $r['moved by save'] = Carbon::parse(DB::table('items')->where('id', $i->id)->value('updated_at'))->getTimestamp() - 1767225600;
        Model::passTime(30);
        $c->save();
        $r['not moved by a save with nothing changed'] = Carbon::parse(DB::table('items')->where('id', $i->id)->value('updated_at'))->getTimestamp() - 1767225600;
        Model::passTime(30);
        $c->delete();
        $r['moved by delete'] = Carbon::parse(DB::table('items')->where('id', $i->id)->value('updated_at'))->getTimestamp() - 1767225600;
        $r['events of the owner overall'] = array_slice(Model::recorded('ev'), $mark);
        Model::passTime(30);
        Child::create(['item_id' => $i->id, 'name' => 'k2']);
        Child::where('name', 'k2')->update(['name' => 'k3']);
        $r['not moved by a builder update'] = Carbon::parse(DB::table('items')->where('id', $i->id)->value('updated_at'))->getTimestamp() - 1767225600;

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class E09_SoftDeletes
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
        $s = SoftItem::create(['name' => 's']);
        $take();
        $r['delete returns'] = $s->delete();
        $r['delete events'] = $take();
        $r['trashed, exists'] = [$s->trashed(), $s->exists];
        $r['deleted_at set in memory'] = $s->deleted_at !== null;
        $r['delete again'] = $s->delete();
        $r['again events'] = $take();
        $r['restore returns'] = $s->restore();
        $r['restore events'] = $take();
        $r['after restore: trashed'] = [$s->trashed(), $s->deleted_at];
        $r['forceDelete returns'] = $s->forceDelete();
        $r['forceDelete events'] = $take();
        $r['exists after forceDelete'] = $s->exists;
        $a = SoftItem::create(['name' => 'a']);
        $b = SoftItem::create(['name' => 'b']);
        $take();
        $r['builder delete returns'] = SoftItem::where('name', 'a')->delete();
        $r['builder delete events'] = $take();
        $r['count, withTrashed, onlyTrashed'] = [SoftItem::count(), SoftItem::withTrashed()->count(), SoftItem::onlyTrashed()->count()];
        $r['find a trashed one'] = [SoftItem::find($a->id), SoftItem::withTrashed()->find($a->id)?->name];
        $r['onlyTrashed restore returns'] = SoftItem::onlyTrashed()->restore();
        $r['restore on the builder events'] = $take();
        $r['destroy returns'] = SoftItem::destroy($b->id);
        $r['destroy again'] = SoftItem::destroy($b->id);
        $r['forceDelete on the builder'] = SoftItem::withTrashed()->where('name', 'b')->forceDelete();
        $r['updated_at moved by soft delete'] = H::t(function () {
            $x = SoftItem::create(['name' => 'u']);
            Model::passTime(10);
            $x->delete();

            return [Carbon::parse(DB::table('soft_items')->where('id', $x->id)->value('updated_at'))->getTimestamp() - 1767225600, $x->updated_at->getTimestamp() - 1767225600];
        });
        $r['refresh of a trashed model'] = H::t(function () {
            $x = SoftItem::create(['name' => 'rt']);
            $x->delete();

            return $x->refresh()->trashed();
        });

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class E11_Strictness
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $i = Item::create(['name' => 'a']);
        Item::create(['name' => 'b']);
        Child::create(['item_id' => $i->id, 'name' => 'k']);
        \Illuminate\Database\Eloquent\Model::preventLazyLoading();
        $loaded = Item::all();
        $r['lazy load with prevention'] = H::t(fn () => $loaded->first()->children->count());
        \Illuminate\Database\Eloquent\Model::preventLazyLoading(false);
        $r['lazy load without'] = H::t(fn () => Item::all()->first()->children->count());

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class E11B_MissingAttribute
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $i = Item::create(['name' => 'a']);
        \Illuminate\Database\Eloquent\Model::preventAccessingMissingAttributes();
        $r['read a missing attribute'] = H::t(fn () => Item::find($i->id)->nope);
        $r['read a column that was not selected'] = H::t(fn () => Item::select('id')->first()->name);
        \Illuminate\Database\Eloquent\Model::preventAccessingMissingAttributes(false);
        $r['without prevention'] = H::t(fn () => Item::find($i->id)->nope);

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class E11C_Discarding
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        \Illuminate\Database\Eloquent\Model::preventSilentlyDiscardingAttributes();
        $r['fillable model with an unfillable key'] = H::t(fn () => (new \App\Probe\Models\Plain(['name' => 'a', 'code' => 'x']))->name);
        \Illuminate\Database\Eloquent\Model::preventSilentlyDiscardingAttributes(false);
        $r['without prevention'] = H::t(fn () => (new \App\Probe\Models\Plain(['name' => 'a', 'code' => 'x']))->name);

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class E12_ReplicateIsAndMisc
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $i = Item::create(['name' => 'a', 'code' => 'K', 'qty' => 3, 'meta' => ['a' => 1]]);
        $copy = $i->replicate();
        $r['replicate: exists, keys'] = [$copy->exists, array_keys($copy->getAttributes())];
        $r['replicate except'] = array_keys($i->replicate(['code'])->getAttributes());
        $r['is'] = [$i->is(Item::find($i->id)), $i->is($copy), $i->is(null), $i->isNot(Item::find($i->id))];
        $r['getKey type'] = gettype(Item::find($i->id)->getKey());
        $r['getTable'] = [(new Item())->getTable(), (new SoftItem())->getTable(), (new Child())->getTable(), (new Label())->getTable()];
        $r['getForeignKey'] = (new Item())->getForeignKey();
        $r['attributes of a new model'] = (new Item())->getAttributes();
        $r['toArray keys'] = array_keys(Item::find($i->id)->toArray());
        $r['jsonSerialize'] = json_decode(json_encode(Item::find($i->id)), true)['created_at'];
        $r['__isset, ArrayAccess'] = [isset($i->name), isset($i->nope), isset($i['name']), $i['qty']];
        $r['makeHidden'] = array_keys($i->makeHidden('code')->toArray());
        $r['append'] = H::t(fn () => array_keys($i->toArray()));
        $r['refresh keeps relations?'] = H::t(function () use ($i) {
            $i->load('children');

            return [$i->relationLoaded('children'), $i->refresh()->relationLoaded('children')];
        });
        $r['load on a collection'] = H::t(fn () => Item::all()->load('children')->first()->relationLoaded('children'));
        $r['collection methods'] = H::t(fn () => [Item::all()->modelKeys(), Item::all()->contains($i), Item::all()->find($i->id)->name, Item::all()->fresh()->count()]);
        $r['model is JSON for a collection'] = Item::all()->toJson() === json_encode(Item::all()->toArray());
        $r['Eloquent collection map'] = H::t(fn () => get_class(Item::all()->map(fn ($x) => $x)));
        $r['collection map to scalars'] = H::t(fn () => get_class(Item::all()->map(fn ($x) => $x->name)));

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class G01_Gate
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $user = new \App\Probe\Models\Item(['name' => 'u']);
        \Illuminate\Support\Facades\Gate::define('edit', fn ($u, $thing = null) => $thing === 'mine');
        $r['guest, no user'] = [\Illuminate\Support\Facades\Gate::allows('edit', 'mine'), \Illuminate\Support\Facades\Gate::denies('edit', 'mine')];
        $r['forUser'] = [\Illuminate\Support\Facades\Gate::forUser($user)->allows('edit', 'mine'), \Illuminate\Support\Facades\Gate::forUser($user)->allows('edit', 'other'), \Illuminate\Support\Facades\Gate::forUser($user)->allows('edit')];
        $r['unknown ability'] = \Illuminate\Support\Facades\Gate::forUser($user)->allows('nope');
        $r['has'] = [\Illuminate\Support\Facades\Gate::has('edit'), \Illuminate\Support\Facades\Gate::has('nope')];
        $r['authorize denied'] = H::t(fn () => \Illuminate\Support\Facades\Gate::forUser($user)->authorize('edit', 'other'));
        $r['authorize message'] = H::m(fn () => \Illuminate\Support\Facades\Gate::forUser($user)->authorize('edit', 'other'));
        $r['authorize returns'] = H::t(fn () => get_class(\Illuminate\Support\Facades\Gate::forUser($user)->authorize('edit', 'mine')));
        $r['inspect'] = H::t(function () use ($user) {
            $response = \Illuminate\Support\Facades\Gate::forUser($user)->inspect('edit', 'other');

            return [$response->allowed(), $response->denied(), $response->message()];
        });
        $r['any, none'] = [\Illuminate\Support\Facades\Gate::forUser($user)->any(['edit', 'nope'], 'mine'), \Illuminate\Support\Facades\Gate::forUser($user)->none(['edit', 'nope'], 'mine')];
        \Illuminate\Support\Facades\Gate::before(fn ($u, $ability) => $ability === 'always' ? true : null);
        \Illuminate\Support\Facades\Gate::define('always', fn () => false);
        $r['before'] = [\Illuminate\Support\Facades\Gate::forUser($user)->allows('always'), \Illuminate\Support\Facades\Gate::forUser($user)->allows('edit', 'mine')];
        $r['allowIf'] = H::t(fn () => \Illuminate\Support\Facades\Gate::forUser($user)->allowIf(true));

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class H01_Http
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        \Illuminate\Support\Facades\Http::fake([
            'a.test/ok' => \Illuminate\Support\Facades\Http::response(['id' => 7, 'nested' => ['k' => 'v']], 201, ['X-Test' => 'yes']),
            'a.test/bad' => \Illuminate\Support\Facades\Http::response('no', 500),
            'a.test/missing' => \Illuminate\Support\Facades\Http::response(null, 404),
            'b.test/*' => \Illuminate\Support\Facades\Http::response('wild'),
        ]);
        $ok = \Illuminate\Support\Facades\Http::get('https://a.test/ok');
        $r['ok'] = [$ok->status(), $ok->ok(), $ok->successful(), $ok->failed(), $ok->json('id'), $ok->json('nested.k'), $ok->json('nope', 'd'), $ok->body()];
        $bad = \Illuminate\Support\Facades\Http::get('https://a.test/bad');
        $r['bad'] = [$bad->status(), $bad->ok(), $bad->failed(), $bad->serverError(), $bad->clientError(), $bad->body(), $bad->json()];
        $r['404'] = [\Illuminate\Support\Facades\Http::get('https://a.test/missing')->clientError(), \Illuminate\Support\Facades\Http::get('https://a.test/missing')->status()];
        $r['throw'] = H::t(fn () => \Illuminate\Support\Facades\Http::get('https://a.test/bad')->throw()->status());
        $r['throw message'] = H::m(fn () => \Illuminate\Support\Facades\Http::get('https://a.test/bad')->throw()->status());
        $r['throw returns the response'] = H::t(fn () => \Illuminate\Support\Facades\Http::get('https://a.test/ok')->throw()->status());
        $r['wildcard'] = \Illuminate\Support\Facades\Http::post('https://b.test/anything', ['a' => 1])->body();
        $attempts = 0;
        \Illuminate\Support\Facades\Http::fake(['r.test/*' => function () use (&$attempts) {
            $attempts++;

            return \Illuminate\Support\Facades\Http::response('x', 500);
        }]);
        $r['retry then throws'] = H::t(fn () => \Illuminate\Support\Facades\Http::retry(3, 0)->get('https://r.test/x')->status());
        $r['attempts made'] = $attempts;
        $attempts = 0;
        $r['retry without throw'] = H::t(fn () => \Illuminate\Support\Facades\Http::retry(3, 0, throw: false)->get('https://r.test/x')->status());
        $r['attempts made without throw'] = $attempts;

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class H02_HttpResponseHeader
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        \Illuminate\Support\Facades\Http::fake(['a.test/ok' => \Illuminate\Support\Facades\Http::response('x', 200, ['X-Test' => 'yes'])]);

        return ['header' => \Illuminate\Support\Facades\Http::get('https://a.test/ok')->header('X-Test')];
        })();
        H::answer($r);
    }
}

#[Scenario]
final class H07_HttpConnectionException
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        $r['connection exception'] = H::t(function () {
            \Illuminate\Support\Facades\Http::fake(['e.test/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('down')]);

            return \Illuminate\Support\Facades\Http::get('https://e.test/x')->status();
        });

        return $r;
        })();
        H::answer($r);
    }
}

#[Scenario]
final class R01B_RedisExistsSeveral
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        Redis::set('a', 1);
        Redis::set('c', 1);

        return ['exists a c' => Redis::exists('a', 'c')];
        })();
        H::answer($r);
    }
}

#[Scenario(workers: 0)]
final class W08_UniqueTwice
{
    #[Process]
    public function run(): void
    {
        UniqueJob::dispatch();
        UniqueJob::dispatch();
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(['waiting after dispatch() twice' => count(Model::waiting())]);
    }
}

#[Scenario(workers: 0)]
final class W08B_UniqueBus
{
    #[Process]
    public function run(): void
    {
        Bus::dispatch(new UniqueJob());
        Bus::dispatch(new UniqueJob());
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(['waiting after Bus::dispatch() twice' => count(Model::waiting())]);
    }
}

#[Scenario(workers: 0)]
final class W08C_UniqueHelper
{
    #[Process]
    public function run(): void
    {
        dispatch(new UniqueJob());
        dispatch(new UniqueJob());
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(['waiting after dispatch(new) twice' => count(Model::waiting())]);
    }
}

#[Scenario(workers: 0)]
final class W09_UniqueExpiry
{
    #[Process]
    public function run(): void
    {
        UniqueFor::dispatch();
        UniqueFor::dispatch();
        $first = count(Model::waiting());
        Model::passTime(31);
        UniqueFor::dispatch();
        Model::record('log', $first);
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(['waiting after two dispatches' => Model::recorded('log')[0], 'after 31 s and a third' => count(Model::waiting())]);
    }
}

#[Scenario(workers: 0)]
final class W40_AfterCommitRollback
{
    #[Process]
    public function run(): void
    {
        config(['queue.default' => 'redis']);
        $try = function (string $name, \Closure $dispatch) {
            try {
                DB::transaction(function () use ($dispatch) {
                    $dispatch();
                    throw new \RuntimeException('rolled back');
                });
            } catch (\RuntimeException) {
            }
            Model::record('log', $name . ': ' . count(Model::waiting()));
        };
        $try('plain job', fn () => PlainJob::dispatch());
        $try('afterCommit property', fn () => AfterCommitProp::dispatch());
        $try('ShouldQueueAfterCommit', fn () => AfterCommitIface::dispatch());
        $try('plain job, ->afterCommit()', fn () => PlainJob::dispatch()->afterCommit());
        $try('ShouldQueueAfterCommit, ->beforeCommit()', fn () => AfterCommitIface::dispatch()->beforeCommit());
        $try('afterCommit property, ->beforeCommit()', fn () => AfterCommitProp::dispatch()->beforeCommit());
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(['waiting after each rollback (running total)' => Model::recorded('log')]);
    }
}

#[Scenario(workers: 0)]
final class W41_AfterCommitCommit
{
    #[Process]
    public function run(): void
    {
        config(['queue.default' => 'redis']);
        $try = function (string $name, \Closure $dispatch) {
            $inside = null;
            DB::transaction(function () use ($dispatch, &$inside) {
                $dispatch();
                $inside = count(Model::waiting());
            });
            Model::record('log', $name . ': inside ' . $inside . ', after ' . count(Model::waiting()));
        };
        $try('plain job', fn () => PlainJob::dispatch());
        $try('afterCommit property', fn () => AfterCommitProp::dispatch());
        $try('ShouldQueueAfterCommit', fn () => AfterCommitIface::dispatch());
        $try('ShouldQueueAfterCommit, ->beforeCommit()', fn () => AfterCommitIface::dispatch()->beforeCommit());
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(['counts' => Model::recorded('log')]);
    }
}

#[Scenario(workers: 0)]
final class W42_AfterCommitConfig
{
    #[Process]
    public function run(): void
    {
        config(['queue.default' => 'redis', 'queue.connections.redis.after_commit' => true]);
        try {
            DB::transaction(function () {
                PlainJob::dispatch();
                Model::record('log', 'inside: ' . count(Model::waiting()));
                throw new \RuntimeException('x');
            });
        } catch (\RuntimeException) {
        }
        Model::record('log', 'after rollback: ' . count(Model::waiting()));
        DB::transaction(function () {
            PlainJob::dispatch()->beforeCommit();
            Model::record('log', 'beforeCommit job inside: ' . count(Model::waiting()));
        });
        Model::record('log', 'after commit: ' . count(Model::waiting()));
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(['log' => Model::recorded('log')]);
    }
}

#[Scenario(workers: 0)]
final class W52_OnQueue
{
    #[Process]
    public function run(): void
    {
        PlainJob::dispatch()->onQueue('emails');
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(['waiting' => Model::waiting()]);
    }
}

#[Scenario]
final class E10_Exceptions
{
    #[Process]
    public function run(): void
    {
        $r = (function () {
        $r = [];
        Item::create(['name' => 'a', 'code' => 'X']);
        $info = function (\Closure $do) {
            try {
                $do();

                return 'nothing thrown';
            } catch (\Throwable $e) {
                return [$e::class, (string) $e->getCode(), $e instanceof \Illuminate\Database\QueryException ? ($e->errorInfo[1] ?? null) : null, substr($e->getMessage(), 0, 60)];
            }
        };
        $r['unique'] = $info(fn () => Item::create(['name' => 'b', 'code' => 'X']));
        $r['foreign key'] = $info(fn () => Child::create(['item_id' => 999, 'name' => 'k']));
        $r['not null'] = $info(fn () => Item::create(['name' => null]));
        $r['no default'] = $info(fn () => DB::table('items')->insert(['code' => 'Y']));
        $r['too long'] = $info(fn () => Item::create(['name' => str_repeat('x', 300)]));
        $r['bad integer'] = $info(fn () => Item::create(['name' => 'q', 'qty' => 'abc']));
        $r['out of range'] = $info(fn () => Item::create(['name' => 'q', 'qty' => 99999999999]));
        $r['unknown column'] = $info(fn () => DB::table('items')->insert(['nope' => 1]));
        $r['unknown table'] = $info(fn () => DB::table('nope')->count());
        $r['delete a parent with a child'] = $info(function () {
            $c = Item::create(['name' => 'p']);
            Child::create(['item_id' => $c->id, 'name' => 'k']);
            DB::table('items')->where('id', $c->id)->delete();
        });
        $r['duplicate pivot'] = $info(function () {
            DB::table('item_label')->insert(['item_id' => 1, 'label_id' => 1]);
            DB::table('item_label')->insert(['item_id' => 1, 'label_id' => 1]);
        });
        $r['rows after the failures'] = Item::count();
        $r['transaction usable after a unique violation'] = H::t(function () {
            return DB::transaction(function () {
                H::t(fn () => Item::create(['name' => 'dup', 'code' => 'X']));

                return Item::create(['name' => 'ok', 'code' => 'Z'])->exists;
            });
        });
        $r['is unique violation exception'] = H::t(fn () => Item::create(['name' => 'dup2', 'code' => 'X']));

        return $r;
        })();
        H::answer($r);
    }
}
