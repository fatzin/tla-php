<?php

namespace Behavior;

use App\Models\Show;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Thumbor\Url\Builder;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Bind;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** What stands for a class of a package that is not installed. */
class FakeBuilder
{
    public static function construct(string $server): string
    {
        return "fake {$server}";
    }
}

/** Providers, policies, Redis, tags and the current request, as Laravel does them. */
#[Scenario]
#[Bind(Builder::class, FakeBuilder::class)]
class Application
{
    /** @param array<string, mixed> $values */
    private function same(string $what, array $values): void
    {
        foreach ($values as $name => [$expected, $actual]) {
            if ($expected !== $actual) {
                Model::record('different', "{$what} {$name}: " . json_encode($actual));
            }
        }
        Model::record('done', $what);
    }

    public function setUp(): void
    {
        User::create(['email' => 'ana@example.com']);
        User::create(['email' => 'bob@example.com']);
        User::create(['email' => 'root@example.com', 'is_admin' => true]);
        Show::create(['user_id' => 1, 'title' => '  Hamlet ']);
    }

    #[Process]
    public function authorize(): void
    {
        $show = Show::first();
        $before = [Gate::allows('view', $show), Gate::allows('create', Show::class), Gate::allows('export', 'csv')];
        Auth::login(User::find(2));
        $message = null;
        try {
            Gate::authorize('rename', $show);
        } catch (AuthorizationException $error) {
            $message = $error->getMessage();
        }
        $this->same('gate', [
            'title trimmed by boot()' => ['Hamlet', $show->title],
            'guest' => [[true, false, false], $before],
            'denied' => ['Not yours.', $message],
            'owner' => [true, User::find(1)->can('rename', $show)],
            'admin' => [true, User::find(3)->can('create', Show::class)],
            'user' => [false, User::find(2)->can('create', Show::class)],
            'defined' => [[true, false, false], [Gate::allows('export', 'csv'), Gate::allows('export', ['pdf']), Gate::allows('unknown')]],
        ]);
        app()->instance('request', Request::create('/shows', 'POST', ['title' => ' Lear ']));
        $this->same('request', [
            'input' => [' Lear ', request('title')],
            'text' => ['lear-2', request()->string('title')->trim()->lower()->append(' 2')->slug()->toString()],
            'of' => [['A', 'B'], Str::of('a b')->upper()->explode(' ')->all()],
            'bound' => ['fake x', Builder::construct('x')],
            'own names' => [[1, 0, 'Hamlet is over'], [Show::rows('Hamlet')->count(), Show::query()->rows('Lear')->count(), $show->fire()]],
        ]);
    }

    private function redis(): void
    {
        $release = "if redis.call('get', KEYS[1]) == ARGV[1] then\n    return redis.call('del', KEYS[1])\nelse\n    return 0\nend";
        $this->same('redis', [
            'missing' => [[null, 0, -2], [Redis::get('a'), Redis::exists('a'), Redis::ttl('a')]],
            'set' => [[true, '5', -1], [Redis::set('a', 5), Redis::get('a'), Redis::ttl('a')]],
            'count' => [[6, 4, 9], [Redis::incr('a'), Redis::decrby('a', 2), Redis::incrby('a', 5)]],
            'NX' => [[true, false, 10], [Redis::set('lock', 'me', 'EX', 10, 'NX'), Redis::set('lock', 'you', 'EX', 10, 'NX'), Redis::ttl('lock')]],
            'release' => [[0, 1, 0], [Redis::eval($release, 1, 'lock', 'you'), Redis::eval($release, 1, 'lock', 'me'), Redis::exists('lock')]],
            'delete' => [[1, null], [Redis::del('a', 'b'), Redis::get('a')]],
        ]);
    }

    #[Process]
    public function cache(): void
    {
        $this->redis();
        $this->tags();
    }

    private function tags(): void
    {
        Cache::tags(['shows', 'home'])->put('first', 'Hamlet', 60);
        Cache::tags('home')->put('other', 1);
        Cache::put('first', 'plain');
        $before = Cache::tags(['shows', 'home'])->get('first');
        Cache::tags('shows')->flush();
        $this->same('tags', [
            'before' => ['Hamlet', $before],
            'flushed' => [null, Cache::tags(['shows', 'home'])->get('first')],
            'other tag' => [1, Cache::tags('home')->get('other')],
            'without tags' => ['plain', Cache::get('first')],
        ]);
    }

    #[AtEnd]
    public function isAsLaravelDoesIt(): bool
    {
        return Model::recorded('different') === [] && count(Model::recorded('done')) === 4;
    }
}

/** $touches moves the updated_at of the owner, in the same way for a new and a deleted ticket. */
#[Scenario]
class Touches
{
    #[Process]
    public function sell(): void
    {
        User::create(['email' => 'ana@example.com']);
        $show = Show::create(['user_id' => 1, 'title' => 'Hamlet']);
        $times = [$show->updated_at->getTimestamp()];
        sleep(5);
        $ticket = Ticket::create(['show_id' => 1, 'user_id' => 1]);
        $times[] = $show->fresh()->updated_at->getTimestamp();
        sleep(5);
        $ticket->save();
        $times[] = $show->fresh()->updated_at->getTimestamp();
        $ticket->delete();
        $times[] = $show->fresh()->updated_at->getTimestamp();
        Model::record('times', array_map(fn (int $time) => $time - $times[0], $times));
    }

    #[AtEnd]
    public function moved(): bool
    {
        return Model::recorded('times') === [[0, 5, 5, 10]];
    }
}

/** What is to be done after the response is done by the same process, at the end, and so after a commit. */
#[Scenario]
class AfterResponse
{
    #[Process]
    public function respond(): void
    {
        DB::transaction(function () {
            dispatch(fn () => Model::record('order', DB::transactionLevel()))->afterResponse();
            Model::record('order', 'transaction');
        });
        Model::record('order', 'response');
    }

    #[AtEnd]
    public function isLast(): bool
    {
        return Model::recorded('order') === ['transaction', 'response', 0];
    }
}
