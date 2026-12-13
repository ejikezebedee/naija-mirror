<?php

use App\Models\User;
use App\Services\Newsroom\NewsroomByline;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One public profile for the newsroom byline (App\Services\Newsroom\NewsroomByline). users.profile_user_id: the
 * account whose public profile this account's bylines use (null: its own). No foreign key, so a rollback or a removed
 * account never blocks anything; User::publicProfile() falls back to the account itself when the target is missing.
 *
 * Rollback: down() gives every account its own profile and address back (from the audit record), then drops the
 * column. No story is changed either way.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Guarded: MariaDB has no transactional DDL, so a run that failed after adding the column must be able to run again.
        if (! Schema::hasColumn('users', 'profile_user_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->unsignedBigInteger('profile_user_id')->nullable()->after('slug')->index();
            });
        }
        User::forgetProfileColumn();
        NewsroomByline::merge();
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'profile_user_id')) {
            return;
        }
        NewsroomByline::separate();
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['profile_user_id']);
            $table->dropColumn('profile_user_id');
        });
        User::forgetProfileColumn();
    }
};
