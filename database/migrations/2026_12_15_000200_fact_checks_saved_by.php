<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who saved a fact-check verdict (SEC-M2, security audit 2026-12): that person may not sign it off, so every verdict
 * readers see was approved by a second person (ArticleWorkflow::signOffFactCheck). Additive and nullable, no backfill:
 * a verdict saved before this column has no known saver and must be saved again before it can be signed off; verdicts
 * already signed off stay as they are. down() drops the column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fact_checks', function (Blueprint $table) {
            $table->foreignId('saved_by')->nullable()->after('rating_explanation')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('fact_checks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('saved_by');
        });
    }
};
