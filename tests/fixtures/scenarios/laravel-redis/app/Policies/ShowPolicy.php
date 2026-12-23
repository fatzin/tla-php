<?php

namespace App\Policies;

use App\Models\Show;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class ShowPolicy
{
    public function before(User $user, string $ability): ?bool
    {
        return $user->is_admin ? true : null;
    }

    public function view(?User $user, Show $show): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function rename(User $user, Show $show): Response
    {
        return $show->user_id === $user->id ? Response::allow() : Response::deny('Not yours.');
    }
}
