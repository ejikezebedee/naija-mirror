<?php

namespace Tests;

use App\Enums\Role;
use App\Models\Article;
use App\Models\Category;
use App\Models\User;
use App\Services\Security\Totp;
use Illuminate\Support\Str;

abstract class TestCase extends \Illuminate\Foundation\Testing\TestCase
{
    /** A test that plays the live site leaves its trusted addresses in a static of Request: later tests must not get them. */
    protected function tearDown(): void
    {
        \Symfony\Component\HttpFoundation\Request::setTrustedHosts([]);
        parent::tearDown();
    }

    /** Create an active staff member with a confirmed authenticator. */
    protected function staff(Role|string $role = Role::Editor, array $attributes = []): User
    {
        $role = $role instanceof Role ? $role : Role::from($role);

        $user = User::create(array_merge([
            'name' => ucfirst(str_replace('_', ' ', $role->value)).' '.Str::random(4),
            'email' => Str::lower($role->value.'-'.Str::random(8)).'@example.invalid',
            'password' => 'a-long-test-password',
            'role' => $role->value,
        ], $attributes));

        $user->forceFill(['mfa_secret' => app(Totp::class)->generateSecret(), 'mfa_confirmed_at' => now()])->save();

        return $user->fresh();
    }

    /** Authenticate the way the login controller does, including the session epoch. */
    protected function signIn(User $user): static
    {
        return $this->actingAs($user)->withSession(['auth.epoch' => $user->session_epoch]);
    }

    /** A reader signed in with the emailed code. */
    protected function withReader(string $hash): static
    {
        \Illuminate\Support\Facades\DB::table('reader_profiles')->insertOrIgnore(['email_hash' => $hash, 'created_at' => now()]);

        return $this->withSession(['reader_hash' => $hash]);
    }

    protected function category(string $slug = 'politics', ?Category $parent = null): Category
    {
        return Category::firstOrCreate(['slug' => $slug], [
            'name' => Str::headline($slug),
            'description' => 'Coverage of '.$slug.'.',
            'parent_id' => $parent?->id,
        ]);
    }

    protected function article(User $author, ?Category $category = null, array $attributes = []): Article
    {
        return Article::create(array_merge([
            'user_id' => $author->id,
            'category_id' => ($category ?? $this->category())->id,
            'title' => 'Example article',
            'slug' => 'example-'.Str::lower(Str::random(6)),
            'excerpt' => 'Summary',
            'body' => 'Body text',
            'status' => 'draft',
            'kind' => 'news',
            'publish_at' => now(),
            'indexable' => true,
        ], $attributes));
    }

    protected function published(User $author, ?Category $category = null, array $attributes = []): Article
    {
        return $this->article($author, $category, array_merge(['status' => 'published', 'publish_at' => now()->subMinute(), 'first_published_at' => now()->subMinute()], $attributes));
    }
}
