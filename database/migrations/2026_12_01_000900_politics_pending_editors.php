<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every user who changed a political record since it was last verified (JSON list of user ids).
 * None of them may verify it; the list resets on verification. See App\Support\EditorTrail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('political_parties', fn (Blueprint $table) => $table->json('pending_editors')->nullable());
        Schema::table('political_figures', fn (Blueprint $table) => $table->json('pending_editors')->nullable());
        Schema::table('legislation', fn (Blueprint $table) => $table->json('pending_editors')->nullable());
        Schema::table('elections', fn (Blueprint $table) => $table->json('pending_editors')->nullable());
        Schema::table('election_results', fn (Blueprint $table) => $table->json('pending_editors')->nullable());
    }

    public function down(): void
    {
        Schema::table('election_results', fn (Blueprint $table) => $table->dropColumn('pending_editors'));
        Schema::table('elections', fn (Blueprint $table) => $table->dropColumn('pending_editors'));
        Schema::table('legislation', fn (Blueprint $table) => $table->dropColumn('pending_editors'));
        Schema::table('political_figures', fn (Blueprint $table) => $table->dropColumn('pending_editors'));
        Schema::table('political_parties', fn (Blueprint $table) => $table->dropColumn('pending_editors'));
    }
};
