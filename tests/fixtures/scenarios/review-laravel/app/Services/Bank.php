<?php
namespace App\Services;
use App\Models\{Account, User, Lead, Post, Doctor};
use Illuminate\Support\Facades\{DB, Cache};
use Illuminate\Database\QueryException;
class Bank
{
    public function naive(int $id, int $amount): bool {
        $a = Account::findOrFail($id);
        if ($a->balance < $amount) { return false; }
        $a->balance -= $amount;
        return $a->save();
    }
    public function inTransaction(int $id, int $amount): bool {
        return DB::transaction(fn () => $this->naive($id, $amount));
    }
    public function locked(int $id, int $amount): bool {
        return DB::transaction(function () use ($id, $amount) {
            $a = Account::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($a->balance < $amount) { return false; }
            $a->decrement('balance', $amount);
            return true;
        });
    }
    public function lockedAfterRead(Account $a, int $amount): bool {
        return DB::transaction(function () use ($a, $amount) {
            Account::whereKey($a->id)->lockForUpdate()->first();
            if ($a->balance < $amount) { return false; }
            $a->update(['balance' => $a->balance - $amount]);
            return true;
        });
    }
    public function conditional(int $id, int $amount): bool {
        return Account::where('id', $id)->where('balance', '>=', $amount)->decrement('balance', $amount) === 1;
    }
    public function optimistic(int $id, int $amount): bool {
        $a = Account::find($id);
        if ($a->balance < $amount) return false;
        return Account::where('id', $id)->where('version', $a->version)
            ->update(['balance' => $a->balance - $amount, 'version' => $a->version + 1]) > 0;
    }
    public function transfer(int $from, int $to, int $amount): void {
        DB::transaction(function () use ($from, $to, $amount) {
            $a = Account::lockForUpdate()->find($from);
            $b = Account::lockForUpdate()->find($to);
            if ($a->balance >= $amount) { $a->decrement('balance', $amount); $b->increment('balance', $amount); }
        });
    }
    public function lead(string $email): void { if (!Lead::where('email', $email)->exists()) { Lead::create(['email' => $email]); } }
    public function user(string $email): void { User::firstOrCreate(['email' => $email]); }
    public function like(int $id): void { $p = Post::find($id); $p->likes = $p->likes + 1; $p->save(); }
    public function likeAtomic(int $id): void { Post::find($id)->increment('likes'); }
    public function leave(int $id): void {
        DB::transaction(function () use ($id) {
            if (Doctor::where('on_call', true)->count() >= 2) { Doctor::whereKey($id)->update(['on_call' => false]); }
        });
    }
    public function cached(): int { return Cache::remember('n', 60, fn () => Post::find(1)->likes); }
    public function likeForget(): void { Cache::forget('n'); Post::find(1)->increment('likes'); }
}
