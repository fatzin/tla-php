<?php

namespace Behavior;

use App\Models\Author;
use App\Models\Comment;
use App\Models\Post;
use App\Models\Tag;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** What Eloquent documents, one process after the other statement by statement. */
#[Scenario]
class Eloquent
{
    private function same(mixed $expected, mixed $actual, string $what): void
    {
        if ($expected !== $actual) {
            throw new \Error("{$what}: " . var_export($expected, true) . ' expected, got ' . var_export($actual, true));
        }
    }

    private function throws(string $class, \Closure $do, string $what): \Throwable
    {
        try {
            $do();
        } catch (\Throwable $error) {
            $this->same(true, $error instanceof $class, $what . ' (' . $error::class . ': ' . $error->getMessage() . ')');

            return $error;
        }
        throw new \Error("{$what}: nothing was thrown");
    }

    #[Process]
    public function run(): void
    {
        // Creating, accessors, casts, events
        $ana = Author::create(['name' => 'ANA', 'settings' => ['theme' => 'dark']]);
        $this->same(1, $ana->id, 'id');
        $this->same('Ana', $ana->name, 'accessor');
        $this->same('A', $ana->initial, 'old accessor');
        $this->same('ana@example.com', $ana->email, 'creating event');
        $this->same(['theme' => 'dark'], $ana->fresh()->settings, 'array cast');
        $this->same('{"theme": "dark"}', DB::table('authors')->value('settings'), 'as stored');
        $this->same(true, $ana->fresh()->is_active, 'bool cast of a default');
        $this->same(null, $ana->is_active, 'defaults of the table are not in the new object');
        $this->same(true, $ana->wasRecentlyCreated, 'wasRecentlyCreated');
        $this->same('2026-01-01 00:00:00', $ana->created_at->format('Y-m-d H:i:s'), 'created_at');
        $this->same(false, array_key_exists('email', $ana->toArray()), 'hidden');

        // Dirty tracking
        $ana->name = 'anna';
        $this->same(true, $ana->isDirty('name'), 'dirty');
        $this->same('Ana', $ana->getOriginal('name'), 'original');
        $ana->save();
        $this->same(true, $ana->wasChanged('name'), 'wasChanged');
        $this->same(false, $ana->isDirty(), 'clean after save');

        // Mass assignment
        $post = new Post(['title' => 'One', 'secret' => 1]);
        $this->same(null, $post->secret, 'not fillable is dropped');
        $this->throws(MassAssignmentException::class, fn () => new class(['a' => 1]) extends \Illuminate\Database\Eloquent\Model {}, 'guarded by default');

        // Relations
        $one = $ana->posts()->create(['title' => 'One', 'views' => 5]);
        $two = $ana->posts()->create(['title' => 'Two', 'views' => 50, 'published_at' => now()->addDay()]);
        $this->same(1, $one->author_id, 'foreign key');
        $this->same('Anna', $one->author->name, 'belongsTo');
        $this->same(['One', 'Two'], $ana->posts->pluck('title')->all(), 'hasMany');
        $this->same(2, $ana->posts()->count(), 'count of a relation');
        $this->same('Two', $ana->latestPost->title, 'latestOfMany');
        $this->same([2], Post::popular()->pluck('id')->all(), 'scope');
        $this->same([1, 2], Post::popular(1)->orderBy('id')->pluck('id')->all(), 'scope with an argument');
        $this->same('2026-01-02', $two->fresh()->published_at->toDateString(), 'datetime cast');
        $bob = Author::create(['name' => 'bob']);
        $this->same(['Anna'], Author::has('posts')->get()->map->name->all(), 'has');
        $this->same(['Bob'], Author::doesntHave('posts')->get()->pluck('name')->all(), 'doesntHave');
        $this->same([1], Author::whereHas('posts', fn ($query) => $query->where('views', '>', 10))->pluck('id')->all(), 'whereHas');
        $this->same([2, 0], Author::withCount('posts')->orderBy('id')->get()->pluck('posts_count')->all(), 'withCount');
        $this->same(55, (int) Author::withSum('posts', 'views')->first()->posts_sum_views, 'withSum');
        $loaded = Author::with('posts.author')->orderBy('id')->get();
        $this->same(true, $loaded[0]->relationLoaded('posts'), 'with');
        $this->same('Anna', $loaded[0]->posts[1]->author->name, 'nested with');
        $this->same(0, $loaded[1]->posts->count(), 'with nothing');
        $two->author()->associate($bob)->save();
        $this->same(2, $two->fresh()->author_id, 'associate');
        $two->author()->associate($ana);
        $two->save();

        // Many to many and morphs
        $red = Tag::create(['name' => 'red']);
        $blue = Tag::create(['name' => 'blue']);
        $one->tags()->attach($red, ['position' => 7]);
        $this->same(7, $one->tags()->first()->pivot->position, 'pivot');
        $this->same(['attached' => [2], 'detached' => [1], 'updated' => []], $one->tags()->sync([2]), 'sync');
        $this->same(['blue'], $one->fresh()->tags->pluck('name')->all(), 'after sync');
        $this->same([1], $blue->posts->pluck('id')->all(), 'the other side');
        $this->same(1, $one->tags()->detach(), 'detach');
        $one->comments()->create(['body' => 'Nice']);
        $comment = Comment::first();
        $this->same(Post::class, $comment->commentable_type, 'morph type');
        $this->same('One', $comment->commentable->title, 'morphTo');

        // Finding
        $this->same(null, Post::find(99), 'find nothing');
        $error = $this->throws(ModelNotFoundException::class, fn () => Post::findOrFail(99), 'findOrFail');
        $this->same('No query results for model [App\Models\Post] 99', $error->getMessage(), 'message');
        $this->same(2, Post::find([1, 2])->count(), 'find several');
        $this->same([1], Post::where('title', 'One')->orWhere(fn ($query) => $query->where('views', '>', 99)->whereNull('published_at'))->pluck('id')->all(), 'nested where');
        $this->same([2], Post::whereNotNull('published_at')->whereBetween('views', [40, 60])->pluck('id')->all(), 'whereBetween');
        $this->same([2], Post::whereTitle('Two')->pluck('id')->all(), 'dynamic where');
        $this->same([2, 1], Post::orderByDesc('views')->pluck('id')->all(), 'orderByDesc');
        $this->same([1 => 'One', 2 => 'Two'], Post::pluck('title', 'id')->all(), 'pluck with a key');
        $this->same(27.5, (float) Post::avg('views'), 'avg');

        // Updating
        $this->same(1, Post::where('id', 1)->update(['views' => DB::raw('views * 2')]), 'update');
        $this->same(10, $one->fresh()->views, 'raw');
        $one->refresh()->increment('views', 5);
        $this->same(15, $one->views, 'increment in memory');
        $this->same(15, Post::find(1)->views, 'increment in the table');
        $this->same(true, Post::updateOrCreate(['title' => 'One'], ['views' => 1])->is($one), 'updateOrCreate');
        $this->same(3, Post::firstOrCreate(['title' => 'Three'], ['author_id' => 2])->id, 'firstOrCreate');

        // Soft deletes
        $bob->delete();
        $this->same(true, $bob->trashed(), 'trashed');
        $this->same(1, Author::count(), 'without the deleted');
        $this->same(2, Author::withTrashed()->count(), 'withTrashed');
        $this->same([2], Author::onlyTrashed()->pluck('id')->all(), 'onlyTrashed');
        $bob->restore();
        $this->same(2, Author::count(), 'restore');
        $bob->forceDelete();
        $this->same(null, Post::find(3), 'the foreign key cascades');

        // Errors and transactions
        $this->throws(UniqueConstraintViolationException::class, fn () => Author::create(['name' => 'x', 'email' => 'ana@example.com']), 'unique');
        $error = $this->throws(QueryException::class, fn () => Post::create(['title' => 'No author', 'author_id' => 77]), 'foreign key');
        $this->same('23000', $error->getCode(), 'SQL state');
        $this->throws(\RuntimeException::class, fn () => DB::transaction(function () {
            Tag::create(['name' => 'gone']);
            throw new \RuntimeException('no');
        }), 'transaction');
        $this->same(0, Tag::where('name', 'gone')->count(), 'rolled back');
        $order = [];
        DB::transaction(function () use (&$order) {
            DB::afterCommit(function () use (&$order) { $order[] = 'after'; });
            try {
                DB::transaction(function () {
                    Tag::create(['name' => 'inner']);
                    throw new \RuntimeException('no');
                });
            } catch (\RuntimeException) {
                $order[] = 'caught';
            }
            Tag::create(['name' => 'outer']);
            $order[] = 'end';
        });
        $this->same(['caught', 'end', 'after'], $order, 'afterCommit');
        $this->same(['red', 'blue', 'outer'], Tag::orderBy('id')->pluck('name')->all(), 'savepoint');

        // The query builder
        $this->same(1, DB::table('tags')->insertOrIgnore(['id' => 9, 'name' => 'nine']), 'insertOrIgnore');
        $this->same(0, DB::table('tags')->insertOrIgnore(['id' => 9, 'name' => 'nine']), 'insertOrIgnore twice');
        DB::table('tags')->upsert([['id' => 9, 'name' => 'NINE'], ['id' => 10, 'name' => 'ten']], ['id'], ['name']);
        $this->same(['NINE', 'ten'], DB::table('tags')->whereIn('id', [9, 10])->orderBy('id')->pluck('name')->all(), 'upsert');
        $rows = DB::table('posts')->join('authors', 'authors.id', '=', 'posts.author_id')->select('posts.title', 'authors.name as author')->orderBy('posts.id')->get();
        $this->same(['One', 'anna'], [$rows[0]->title, $rows[0]->author], 'join');
        $row = DB::table('posts')->selectRaw('author_id, count(*) as total')->groupBy('author_id')->having('total', '>', 1)->first();
        $this->same(2, $row->total, 'group by');
        $this->same(1, DB::update('update posts set views = views + ? where id = ?', [1, 1]), 'raw update');
        $this->same(2, DB::selectOne('select views from posts where id = 1')->views, 'raw select');
        $seen = [];
        Post::chunkById(1, function ($posts) use (&$seen) { $seen[] = $posts->first()->id; });
        $this->same([1, 2], $seen, 'chunkById');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
