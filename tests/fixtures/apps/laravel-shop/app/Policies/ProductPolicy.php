<?php
namespace App\Policies;
use App\Models\{Product, User};
use Illuminate\Auth\Access\Response;
class ProductPolicy { public function update(User $user, Product $product): Response { return $user->is_admin ? Response::allow() : Response::deny('Only the shop does that.'); } }
