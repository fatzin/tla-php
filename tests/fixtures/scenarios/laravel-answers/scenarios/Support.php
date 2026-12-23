<?php

namespace Scenarios;

use App\Probe\H;
use App\Probe\Models\Child;
use App\Probe\Models\Item;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;

// Each check runs in Laravel too; what it answers there is in answers.json.

#[Scenario]
final class SupportChecks
{
    #[Process]
    public function run(): void
    {
        $answers = [];
        foreach (['a01_arr_and_helpers', 'a01b_data_set', 'c01_collection', 'c01b_join_last_glue', 'd01_container', 's01_plural', 's01b_singular', 's02_case_conversions', 's03_slug_and_friends', 't01_carbon', 't02_end_of_week', 't03_diff_in_months', 't06_timezone_argument', 't06b_now_in_a_timezone', 't07_set_timezone', 't08_add_weekdays', 't09_add_float', 't10_date_facade', 't11_create_from_timestamp'] as $check) {
            $answers[$check] = $this->{$check}();
        }
        H::answer($answers);
    }

    private function a01_arr_and_helpers(): array
    {
        $r = [];
        $r['Arr::get dotted'] = [Arr::get(['a' => ['b' => 1]], 'a.b'), Arr::get(['a' => 1], 'a.b', 'd'), Arr::get([1, 2], 1), Arr::get(['a.b' => 1], 'a.b')];
        $r['Arr::has'] = [Arr::has(['a' => ['b' => null]], 'a.b'), Arr::has(['a' => 1], ['a', 'b'])];
        $r['Arr::set'] = H::t(function () {
            $a = [];
            Arr::set($a, 'x.y', 1);
            Arr::set($a, 'x.z', 2);

            return $a;
        });
        $r['Arr::only, except'] = [Arr::only(['a' => 1, 'b' => 2], 'a'), Arr::except(['a' => 1, 'b' => 2], ['a'])];
        $r['Arr::wrap'] = [Arr::wrap(null), Arr::wrap('a'), Arr::wrap(['a'])];
        $r['Arr::first, last'] = [Arr::first([1, 2, 3], fn ($x) => $x > 1), Arr::first([], null, 'd'), Arr::last([1, 2, 3])];
        $r['Arr::flatten'] = [Arr::flatten([1, [2, [3]]]), Arr::flatten([1, [2, [3]]], 1)];
        $r['Arr::pluck'] = Arr::pluck([['a' => 1], ['a' => 2]], 'a');
        $r['Arr::collapse'] = Arr::collapse([[1], [2, 3]]);
        $r['Arr::isAssoc'] = [Arr::isAssoc([1, 2]), Arr::isAssoc(['a' => 1])];
        $r['data_get'] = [data_get(['a' => [['b' => 1], ['b' => 2]]], 'a.*.b'), data_get((object) ['a' => 1], 'a'), data_get(['a' => 1], 'b', 'd'), data_get([['x' => 1]], '0.x')];
        $r['value, tap, with'] = [value(fn () => 5), value(7), tap(5, fn ($x) => $x + 1), with(5, fn ($x) => $x + 1)];
        $r['optional'] = [optional(null)->a, optional((object) ['a' => 1])->a, optional(null, fn ($x) => 1)];
        $r['filled, blank'] = [filled(0), filled(''), filled(null), filled('  '), blank('  '), blank(0), blank(false), blank([])];
        $r['collect, retry'] = H::t(function () {
            $n = 0;

            return retry(3, function () use (&$n) {
                $n++;
                if ($n < 3) {
                    throw new \RuntimeException('x');
                }

                return $n;
            });
        });
        $r['abort'] = H::t(fn () => abort_if(true, 403, 'no'));
        $r['abort message'] = H::m(fn () => abort(404));
        $r['throw_if'] = H::t(fn () => throw_if(true, \RuntimeException::class, 'x'));
        $r['class_basename'] = [class_basename('App\Models\Post'), class_basename(new Item())];
        $r['now, today'] = [now()->toDateTimeString(), today()->toDateTimeString(), now()->timestamp];
        $r['config'] = [config('shop.limits.daily'), config('shop.nothing', 'd'), config('shop.key')];
        $r['config set'] = H::t(function () {
            config(['shop.extra' => 5]);

            return [config('shop.extra'), config()->has('shop.extra'), config('shop.limits')];
        });
        $r['env'] = [env('NOPE_NOT_SET', 'dflt'), env('NOPE_NOT_SET')];

        return $r;
    }

    private function a01b_data_set(): array
    {
        $a = ['x' => 1];
        data_set($a, 'y.z', 2);

        return ['data_set' => $a];
    }

    private function c01_collection(): array
    {
        $r = [];
        $r['sort'] = collect([3, 1, 2])->sort()->values()->all();
        $r['sort keeps keys'] = collect([3, 1, 2])->sort()->all();
        $r['sortBy mixed'] = collect([['n' => 'b'], ['n' => 'a'], ['n' => 'B']])->sortBy('n')->pluck('n')->all();
        $r['sortByDesc stable'] = collect([['n' => 1, 'i' => 'a'], ['n' => 1, 'i' => 'b'], ['n' => 2, 'i' => 'c']])->sortByDesc('n')->pluck('i')->all();
        $r['sum of strings'] = collect(['1', '2.5', 3])->sum();
        $r['sum of nothing'] = collect([])->sum();
        $r['avg of nothing'] = collect([])->avg();
        $r['avg ints'] = collect([1, 2])->avg();
        $r['max, min strings'] = [collect(['b', 'a', 'c'])->max(), collect(['b', 'a', 'c'])->min()];
        $r['max with nulls'] = collect([null, 3, 1])->max();
        $r['groupBy bool, null'] = collect([['k' => true], ['k' => false], ['k' => null]])->groupBy('k')->map->count()->all();
        $r['groupBy preserve keys'] = collect([['k' => 'a'], ['k' => 'a']])->groupBy('k', true)->map(fn ($g) => array_keys($g->all()))->all();
        $r['pluck with key'] = collect([['id' => 1, 'n' => 'a'], ['id' => 2, 'n' => 'b']])->pluck('n', 'id')->all();
        $r['pluck dotted'] = collect([['a' => ['b' => 1]], ['a' => ['b' => 2]]])->pluck('a.b')->all();
        $r['unique loose'] = collect([1, '1', 2, 2.0, 'a', 'A'])->unique()->values()->all();
        $r['unique strict'] = collect([1, '1', 2, 2.0])->unique(null, true)->values()->all();
        $r['unique by key'] = collect([['k' => 1, 'v' => 'a'], ['k' => 1, 'v' => 'b']])->unique('k')->pluck('v')->all();
        $r['keyBy duplicate'] = collect([['id' => 1, 'v' => 'a'], ['id' => 1, 'v' => 'b']])->keyBy('id')->map->v->all();
        $r['merge numeric keys'] = collect([1 => 'a', 2 => 'b'])->merge([1 => 'c'])->all();
        $r['merge string keys'] = collect(['a' => 1])->merge(['a' => 2, 'b' => 3])->all();
        $r['union'] = collect(['a' => 1])->union(['a' => 2, 'b' => 3])->all();
        $r['concat'] = collect([1])->concat([2, 3])->all();
        $r['chunk'] = collect([1, 2, 3, 4, 5])->chunk(2)->map->values()->all();
        $r['flatten depth'] = collect([1, [2, [3, [4]]]])->flatten(1)->all();
        $r['zip'] = collect([1, 2])->zip(['a', 'b'])->toArray();
        $r['diff loose'] = collect([1, '2', 3])->diff([2.0, '3'])->values()->all();
        $r['diff strings'] = collect(['1', '1.0'])->diff(['1'])->values()->all();
        $r['intersect'] = collect([1, 2, 3])->intersect([2, 3, 4])->values()->all();
        $r['contains loose, strict'] = [collect([1, 2])->contains('1'), collect([1, 2])->containsStrict('1'), collect([['a' => 1]])->contains('a', 1), collect([0])->contains('a')];
        $r['where loose'] = collect([['a' => 1], ['a' => '1'], ['a' => 2]])->where('a', 1)->count();
        $r['where operators'] = [collect([['a' => 1], ['a' => 2], ['a' => 3]])->where('a', '>', 1)->count(), collect([['a' => 1], ['a' => 2]])->where('a', '!=', 1)->count(), collect([['a' => 1], ['a' => 2]])->where('a', '<>', 1)->count()];
        $r['whereIn'] = collect([['a' => 1], ['a' => 2]])->whereIn('a', ['1'])->count();
        $r['firstWhere'] = collect([['a' => 1, 'n' => 'x'], ['a' => 2, 'n' => 'y']])->firstWhere('a', 2)['n'];
        $r['first with default'] = [collect([])->first(), collect([])->first(null, 'd'), collect([1, 2])->first(fn ($x) => $x > 1), collect([])->first(fn () => true, fn () => 'lazy')];
        $r['last'] = [collect([1, 2, 3])->last(), collect([1, 2, 3])->last(fn ($x) => $x < 3), collect([])->last()];
        $r['implode'] = [collect(['a', 'b'])->implode(','), collect([['n' => 'a'], ['n' => 'b']])->implode('n', '-')];
        $r['join'] = collect(['a', 'b', 'c'])->join(', ');
        $r['reduce'] = collect([1, 2, 3])->reduce(fn ($carry, $x) => $carry + $x, 10);
        $r['take, skip, slice'] = [collect([1, 2, 3, 4])->take(2)->all(), collect([1, 2, 3, 4])->take(-2)->values()->all(), collect([1, 2, 3, 4])->skip(3)->values()->all(), collect([1, 2, 3, 4])->slice(1, 2)->all()];
        $r['pop, shift, push, prepend'] = H::t(function () {
            $c = collect([1, 2]);
            $c->push(3);
            $c->prepend(0);

            return [$c->pop(), $c->shift(), $c->all()];
        });
        $r['pull, forget, put'] = H::t(function () {
            $c = collect(['a' => 1, 'b' => 2]);

            return [$c->pull('a'), $c->forget('b')->all(), $c->put('c', 3)->all()];
        });
        $r['search'] = [collect([1, 2, 3])->search(2), collect([1, 2, 3])->search('2'), collect([1, 2, 3])->search('2', true), collect([1, 2, 3])->search(fn ($x) => $x > 1)];
        $r['countBy'] = collect(['a', 'b', 'a'])->countBy()->all();
        $r['partition'] = collect([1, 2, 3, 4])->partition(fn ($x) => $x % 2)->map->values()->all();
        $r['filter keeps keys'] = collect([1, 0, 2, null])->filter()->all();
        $r['reject'] = collect([1, 2, 3])->reject(fn ($x) => $x === 2)->values()->all();
        $r['map keys'] = collect(['a' => 1, 'b' => 2])->map(fn ($x, $k) => $k . $x)->all();
        $r['mapWithKeys'] = collect([['id' => 1, 'n' => 'a']])->mapWithKeys(fn ($x) => [$x['id'] => $x['n']])->all();
        $r['flatMap'] = collect([[1, 2], [3]])->flatMap(fn ($x) => $x)->all();
        $r['isEmpty, isNotEmpty'] = [collect([])->isEmpty(), collect([0])->isNotEmpty()];
        $r['toArray of nested'] = collect([collect([1]), [2]])->toArray();
        $r['keys, values, flip'] = [collect(['a' => 1])->keys()->all(), collect([3 => 'x'])->values()->all(), collect(['a' => 1])->flip()->all()];
        $r['reverse'] = collect([1, 2, 3])->reverse()->all();
        $r['only, except'] = [collect(['a' => 1, 'b' => 2])->only(['a'])->all(), collect(['a' => 1, 'b' => 2])->except('a')->all()];
        $r['times, range, wrap'] = [Collection::times(3, fn ($i) => $i * 2)->all(), collect(range(1, 3))->all(), Collection::wrap('a')->all(), Collection::wrap(null)->all()];
        $r['sole'] = H::t(fn () => collect([1])->sole());
        $r['sole many'] = H::t(fn () => collect([1, 2])->sole());
        $r['firstOrFail'] = H::t(fn () => collect([])->firstOrFail());
        $r['get, has'] = [collect(['a' => null])->get('a', 'd'), collect(['a' => null])->has('a'), collect(['a' => 1])->get('b', fn () => 'lazy')];
        $r['higher order'] = collect([['n' => 2], ['n' => 3]])->sum->n;
        $r['sortKeys, sortDesc'] = [collect(['b' => 1, 'a' => 2])->sortKeys()->all(), collect([1, 3, 2])->sortDesc()->values()->all()];
        $r['array access'] = H::t(function () {
            $c = collect(['a' => 1]);
            $c['b'] = 2;

            return [$c['a'], isset($c['b']), isset($c['z']), count($c)];
        });

        return $r;
    }

    private function c01b_join_last_glue(): array
    {
        return ['join' => collect(['a', 'b', 'c'])->join(', ', ' and ')];
    }

    private function d01_container(): array
    {
        $r = [];
        $r['make with parameters'] = H::t(fn () => app()->make(\App\Probe\Events\Evt::class, ['name' => 'made'])->name);
        $r['singleton vs bind'] = H::t(function () {
            app()->singleton('probe.single', fn () => new \stdClass());
            app()->bind('probe.each', fn () => new \stdClass());

            return [app('probe.single') === app('probe.single'), app('probe.each') === app('probe.each')];
        });
        $r['instance'] = H::t(function () {
            $o = new \stdClass();
            app()->instance('probe.inst', $o);

            return [app('probe.inst') === $o, app()->bound('probe.inst'), app()->bound('probe.nope')];
        });
        $r['bind an interface'] = H::t(function () {
            app()->bind(\Illuminate\Contracts\Config\Repository::class, fn () => 'x');

            return app(\Illuminate\Contracts\Config\Repository::class);
        });
        $r['resolving a class with a default'] = H::t(fn () => app(\App\Probe\Events\Evt::class)->name);
        $r['call with injection'] = H::t(fn () => app()->call(fn (\App\Probe\Events\Evt $e, $x = 5) => [$e->name, $x]));
        $r['call with parameters'] = H::t(fn () => app()->call(fn ($a, $b = 2) => [$a, $b], ['a' => 1]));

        return $r;
    }

    private function s01_plural(): array
    {
        $r = [];
        foreach (['category', 'box', 'bus', 'status', 'person', 'child', 'day', 'key', 'leaf', 'analysis', 'quiz', 'tomato', 'photo', 'mouse', 'sheep', 'media', 'data', 'address', 'index', 'axis', 'wolf', 'knife', 'church', 'dish', 'ox', 'criterion', 'virus', 'alias', 'hero', 'potato', 'man', 'woman', 'foot', 'tooth', 'goose', 'half', 'life', 'shelf', 'staff', 'news', 'series', 'fish', 'deer', 'money', 'information', 'equipment', 'user', 'tag', 'Order', 'OrderItem', 'BlogPost', 'Category', 'Child', 'Status', 'Address', 'Person', 'Mouse', 'Bus', 'Match', 'Tax', 'Wife', 'Cactus', 'Matrix', 'Vertex', 'Datum', 'Thesis', 'Crisis', 'Cherry', 'Boy', 'Story', 'Company', 'Currency', 'Price', 'License', 'Access', 'Process', 'Class'] as $word) {
            $r[$word] = Str::plural($word);
        }
        $r['count 1'] = Str::plural('apple', 1);
        $r['count 0'] = Str::plural('apple', 0);
        $r['pluralStudly'] = [Str::pluralStudly('UserProfile'), Str::pluralStudly('Category'), Str::pluralStudly('Child')];

        return $r;
    }

    private function s01b_singular(): array
    {
        $r = [];
        foreach (['categories', 'boxes', 'buses', 'statuses', 'people', 'children', 'days', 'leaves', 'analyses', 'quizzes', 'mice', 'media', 'data', 'addresses', 'indices', 'news', 'series', 'users'] as $word) {
            $r[$word] = Str::singular($word);
        }

        return $r;
    }

    private function s02_case_conversions(): array
    {
        $r = [];
        foreach (['BlogPost', 'blog_post', 'XMLParser', 'fooBar', 'foo bar', 'FOO_BAR', 'user-name', 'éclair', 'Olá Mundo', '  trim  ', 'already_snake', 'HTMLParser2', 'a1B2', '', 'ID', 'userID'] as $text) {
            $r[$text] = ['snake' => Str::snake($text), 'studly' => Str::studly($text), 'camel' => Str::camel($text), 'kebab' => Str::kebab($text), 'title' => Str::title($text), 'ucfirst' => Str::ucfirst($text), 'lower' => Str::lower($text), 'upper' => Str::upper($text)];
        }

        return $r;
    }

    private function s03_slug_and_friends(): array
    {
        $r = [];
        foreach (['Hello World', 'A b_C!', 'Olá Mundo', 'Ação & Reação', 'a--b', 'C# & .NET', "it's", 'Ünïcödé', 'x@y.com', '日本語', '  spaced  out  ', 'Rock & Roll', 'one_two three', '100% sure', 'ß', 'Æsop'] as $text) {
            $r['slug ' . $text] = Str::slug($text);
        }
        $r['slug with separator'] = Str::slug('Hello World', '_');
        $r['limit'] = [Str::limit('Hello world', 5), Str::limit('Hi', 5), Str::limit('Hello world', 5, '…'), Str::limit('Olá mundo cruel', 6), Str::limit('日本語のテキスト', 6)];
        $r['squish'] = Str::squish("  a \n b\t c  ");
        $r['isUuid'] = [Str::isUuid('550e8400-e29b-41d4-a716-446655440000'), Str::isUuid("550e8400-e29b-41d4-a716-446655440000\n"), Str::isUuid('nope'), Str::isUuid(5)];
        $r['contains'] = [Str::contains('abc', 'b'), Str::contains('abc', ['x', 'c']), Str::contains('abc', ''), Str::contains('abc', [])];
        $r['startsWith, endsWith'] = [Str::startsWith('abc', 'a'), Str::startsWith('abc', ''), Str::endsWith('abc', ['x', 'c'])];
        $r['after, before'] = [Str::after('a.b.c', '.'), Str::after('abc', 'x'), Str::before('a.b.c', '.'), Str::before('abc', 'x'), Str::after('abc', '')];
        $r['is'] = [Str::is('a*', 'abc'), Str::is('*c', 'abc'), Str::is('a', 'A'), Str::is(['x', 'a*'], 'abc'), Str::is('a*c', "a\nc")];
        $r['mask'] = [Str::mask('abcdef', '*', 2), Str::mask('abcdef', '*', 2, 2), Str::mask('abcdef', '*', -2)];
        $r['padLeft, replace'] = [Str::padLeft('5', 3, '0'), Str::replace('a', 'b', 'aaa'), Str::replace('A', 'b', 'aaa')];
        $r['length, substr'] = [Str::length('éé'), Str::substr('éabc', 1, 2), Str::substr('abc', -2)];
        $r['of'] = Str::of('  Hello World ')->trim()->lower()->replace('o', '0')->append('!')->toString();
        $r['of snake'] = Str::of('fooBar')->snake()->upper()->toString();
        $r['of explode'] = Str::of('a,b,c')->explode(',')->all();
        $r['random length, uuid length'] = [strlen(Str::random(10)), strlen((string) Str::uuid()), strlen((string) Str::ulid())];

        return $r;
    }

    private function t01_carbon(): array
    {
        $r = [];
        $r['now'] = [now()->toDateTimeString(), now()->timestamp, Carbon::now()->format('c'), now()->toIso8601String()];
        $r['today, tomorrow, yesterday'] = [Carbon::today()->toDateTimeString(), Carbon::tomorrow()->toDateString(), Carbon::yesterday()->toDateString()];
        $r['parse'] = [Carbon::parse('2026-03-04 05:06:07')->toDateTimeString(), Carbon::parse('2026-03-04')->toDateTimeString(), Carbon::parse('tomorrow noon')->toDateTimeString(), Carbon::parse('next monday')->toDateString(), Carbon::parse('+1 week')->toDateString(), Carbon::parse('last day of february 2026')->toDateString()];
        $r['add overflow'] = [Carbon::parse('2026-01-31')->addMonth()->toDateString(), Carbon::parse('2026-01-31')->addMonthNoOverflow()->toDateString(), Carbon::parse('2024-02-29')->addYear()->toDateString(), Carbon::parse('2026-03-31')->subMonth()->toDateString()];
        $r['add units'] = [now()->addDays(3)->toDateString(), now()->addHours(25)->toDateTimeString(), now()->addMinutes(90)->toTimeString(), now()->addWeeks(2)->toDateString(), now()->addSeconds(61)->toTimeString(), now()->subDay()->toDateString(), now()->addDay()->toDateString()];
        $r['start and end'] = [now()->startOfDay()->toDateTimeString(), now()->endOfDay()->format('Y-m-d H:i:s.u'), now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString(), now()->startOfWeek()->toDateString(), now()->startOfYear()->toDateString(), now()->startOfHour()->toTimeString()];
        $r['diffs'] = [Carbon::parse('2026-01-01')->diffInDays(Carbon::parse('2026-01-04')), Carbon::parse('2026-01-04')->diffInDays(Carbon::parse('2026-01-01')), Carbon::parse('2026-01-04')->diffInDays(Carbon::parse('2026-01-01'), true), Carbon::parse('2026-01-01 00:00')->diffInHours(Carbon::parse('2026-01-01 05:30')), Carbon::parse('2026-01-01')->diffInMinutes(Carbon::parse('2026-01-01 00:01:30')), now()->diffInSeconds(now()->addMinute())];
        $r['compare'] = [now()->isPast(), now()->addSecond()->isFuture(), now()->isToday(), now()->gt(now()->subSecond()), now()->eq(now()), now()->between(now()->subDay(), now()->addDay()), now()->isSameDay(now()->addHours(5)), Carbon::parse('2026-01-03')->isWeekend()];
        $r['props'] = [now()->year, now()->month, now()->day, now()->dayOfWeek, now()->dayOfYear, now()->daysInMonth, now()->hour];
        $r['formats'] = [now()->format('D, d M Y'), now()->toDateString(), now()->toDateTimeString(), json_encode(now()), (string) now(), now()->toISOString(), now()->toAtomString()];
        $r['create'] = [Carbon::create(2026, 2, 31)->toDateString(), Carbon::create(2026, 5, 6, 7, 8, 9)->toDateTimeString()];
        $r['copy is a copy'] = H::t(function () {
            $a = now();
            $b = $a->copy()->addDay();

            return [$a->toDateString(), $b->toDateString()];
        });
        $r['mutation'] = H::t(function () {
            $a = now();
            $a->addDay();

            return $a->toDateString();
        });
        $r['min, max'] = [now()->min(now()->addDay())->toDateString(), now()->max(now()->addDay())->toDateString()];
        $r['setDate, setTime'] = [now()->setDate(2020, 2, 3)->toDateString(), now()->setTime(5, 6)->toTimeString(), now()->setTime(5, 6, 7)->format('H:i:s.u')];
        $r['carbon as a cache ttl'] = H::t(fn () => Cache::put('t', 1, now()->addMinute()));

        return $r;
    }

    private function t02_end_of_week(): array
    {
        return ['end of week' => now()->endOfWeek()->toDateString(), 'end of year' => now()->endOfYear()->toDateString()];
    }

    private function t03_diff_in_months(): array
    {
        return ['diffInMonths' => Carbon::parse('2026-01-31')->diffInMonths(Carbon::parse('2026-03-01'))];
    }

    private function t06_timezone_argument(): array
    {
        return ['parse with a timezone' => Carbon::parse('2026-01-01 12:00', 'America/Sao_Paulo')->timestamp - 1767225600];
    }

    private function t06b_now_in_a_timezone(): array
    {
        return ['now in Tokyo' => now('Asia/Tokyo')->format('H:i')];
    }

    private function t07_set_timezone(): array
    {
        return ['setTimezone' => now()->setTimezone('America/Sao_Paulo')->format('Y-m-d H:i T')];
    }

    private function t08_add_weekdays(): array
    {
        return ['addWeekdays' => Carbon::parse('2026-01-02')->addWeekdays(3)->toDateString()];
    }

    private function t09_add_float(): array
    {
        return ['addDays(1.5)' => now()->addDays(1.5)->toDateTimeString()];
    }

    private function t10_date_facade(): array
    {
        return ['Date::now' => \Illuminate\Support\Facades\Date::now()->toDateString()];
    }

    private function t11_create_from_timestamp(): array
    {
        return ['createFromTimestamp' => [Carbon::createFromTimestamp(1767225600)->toDateTimeString(), Carbon::createFromTimestamp(1767225600)->timezoneName]];
    }
}
