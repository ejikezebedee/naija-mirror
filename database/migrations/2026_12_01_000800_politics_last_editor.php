<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who last changed a political record. Verification must be independent of both the
 * person who created the record and the person who last edited it.
 * (Explicit per-table statements so static analysis can see the column.)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('political_parties', fn (Blueprint $table) => $table->foreignId('last_edited_by')->nullable()->constrained('users')->nullOnDelete());
        Schema::table('political_figures', fn (Blueprint $table) => $table->foreignId('last_edited_by')->nullable()->constrained('users')->nullOnDelete());
        Schema::table('legislation', fn (Blueprint $table) => $table->foreignId('last_edited_by')->nullable()->constrained('users')->nullOnDelete());
        Schema::table('elections', fn (Blueprint $table) => $table->foreignId('last_edited_by')->nullable()->constrained('users')->nullOnDelete());
        Schema::table('election_results', fn (Blueprint $table) => $table->foreignId('last_edited_by')->nullable()->constrained('users')->nullOnDelete());
    }

    public function down(): void
    {
        Schema::table('election_results', fn (Blueprint $table) => $table->dropConstrainedForeignId('last_edited_by'));
        Schema::table('elections', fn (Blueprint $table) => $table->dropConstrainedForeignId('last_edited_by'));
        Schema::table('legislation', fn (Blueprint $table) => $table->dropConstrainedForeignId('last_edited_by'));
        Schema::table('political_figures', fn (Blueprint $table) => $table->dropConstrainedForeignId('last_edited_by'));
        Schema::table('political_parties', fn (Blueprint $table) => $table->dropConstrainedForeignId('last_edited_by'));
    }
};
