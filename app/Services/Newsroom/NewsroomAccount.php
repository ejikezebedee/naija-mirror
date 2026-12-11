<?php

namespace App\Services\Newsroom;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * The automated newsroom's system account (role ai_desk, users.is_system). It is the byline and the recorded author
 * and approver of the stories the API publishes. It can never sign in: its password is random and unknown, and every
 * sign-in path refuses system accounts. Created by `php artisan newsroom:account`, never by a request.
 */
class NewsroomAccount
{
    /** The system account, if it exists (the oldest one, should there ever be two). */
    public function find(): ?User
    {
        return User::query()->where('is_system', true)->where('role', Role::AiDesk->value)->orderBy('id')->first();
    }

    /** The system account, created when missing. */
    public function ensure(): User
    {
        $existing = $this->find();
        if ($existing !== null) {
            return $existing;
        }

        $user = User::query()->create([
            'name' => (string) config('newsroom_api.account.name'),
            'email' => (string) config('newsroom_api.account.email'),
            'password' => Str::random(64),
            'role' => Role::AiDesk->value,
            'is_active' => true,
        ]);
        $user->forceFill(['is_system' => true])->save();

        return $user->fresh() ?? $user;
    }
}
