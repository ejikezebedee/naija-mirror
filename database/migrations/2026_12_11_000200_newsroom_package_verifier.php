<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Separation of duties for the automated newsroom (docs/newsroom/ARCHITECTURE.md §5): the token that verified a
 * package is recorded on the package, so publication can refuse the verifying token as well as the submitting one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('newsroom_packages', function (Blueprint $table) {
            $table->foreignId('verified_by_token_id')->nullable()->after('newsroom_token_id')->constrained('newsroom_tokens')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('newsroom_packages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('verified_by_token_id');
        });
    }
};
