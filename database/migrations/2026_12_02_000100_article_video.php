<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Optional featured YouTube video per article, stored in canonical form (https://www.youtube.com/watch?v=<id>). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('articles', fn (Blueprint $table) => $table->string('video_url', 255)->nullable());
    }

    public function down(): void
    {
        Schema::table('articles', fn (Blueprint $table) => $table->dropColumn('video_url'));
    }
};
