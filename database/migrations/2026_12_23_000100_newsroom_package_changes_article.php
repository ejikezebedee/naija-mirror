<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The live story a package updates or corrects (null: the package is a new story). ARCHITECTURE.md §5, "Changing a live story". */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('newsroom_packages', function (Blueprint $table) {
            $table->foreignId('changes_article_id')->nullable()->after('article_id')->constrained('articles')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('newsroom_packages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('changes_article_id');
        });
    }
};
