<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('slug', 140)->nullable()->unique();
            $table->string('job_title', 120)->nullable();
            $table->text('bio')->nullable();
            $table->string('public_email', 255)->nullable();
            $table->json('profile_links')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('session_epoch')->default(0);
            $table->text('mfa_secret')->nullable();
            $table->timestamp('mfa_confirmed_at')->nullable();
            $table->unsignedBigInteger('mfa_last_used_step')->nullable();
            $table->text('mfa_recovery_codes')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamp('password_changed_at')->nullable();
        });

        // Public author URLs use a stable slug instead of the numeric id.
        $taken = [];
        foreach (DB::table('users')->orderBy('id')->get(['id', 'name']) as $user) {
            $base = Str::slug($user->name) ?: 'staff';
            $slug = $base;
            for ($i = 2; in_array($slug, $taken, true); $i++) {
                $slug = $base.'-'.$i;
            }
            $taken[] = $slug;
            DB::table('users')->where('id', $user->id)->update(['slug' => $slug]);
        }

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('password_reset_tokens');
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['slug']);
            $table->dropColumn([
                'slug', 'job_title', 'bio', 'public_email', 'profile_links', 'is_active', 'session_epoch',
                'mfa_secret', 'mfa_confirmed_at', 'mfa_last_used_step', 'mfa_recovery_codes', 'last_login_at',
                'password_changed_at',
            ]);
        });
    }
};
