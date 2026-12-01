<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Podcast episodes are articles of kind "podcast" with an attached audio file (podcast_audios), plus a
 * top-level "Podcast" section for the navigation. Existing sections are never changed; rollback removes the
 * section only while it has no articles and no sub-sections.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('podcast_audios', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            // Path on the public disk (served directly by nginx, so HTTP Range requests and seeking work).
            $table->string('path', 255);
            $table->string('original_name', 200);
            $table->string('mime', 60);
            $table->unsignedBigInteger('size');
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->char('sha256', 64)->index();
            // clean | unavailable (stored only when MEDIA_ALLOW_UNSCANNED is true); infected files are never stored.
            $table->string('scan_status', 20);
            $table->string('scan_detail', 255)->nullable();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::table('articles', function (Blueprint $table) {
            $table->foreignId('audio_id')->nullable()->after('affiliate_links')->constrained('podcast_audios')->nullOnDelete();
            $table->unsignedInteger('episode_number')->nullable()->after('audio_id');
            $table->unsignedSmallInteger('season_number')->nullable()->after('episode_number');
            $table->boolean('explicit')->default(false)->after('season_number');
        });

        if (! DB::table('categories')->where('slug', 'podcast')->exists()) {
            $position = max(100, (int) DB::table('categories')->whereNull('parent_id')->max('position') + 1);
            DB::table('categories')->insert([
                'name' => 'Podcast',
                'slug' => 'podcast',
                'description' => 'Conversations and audio reports from The Naija Mirror.',
                'position' => $position,
                'parent_id' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        $category = DB::table('categories')->where('slug', 'podcast')->first();
        if ($category !== null
            && ! DB::table('articles')->where('category_id', $category->id)->exists()
            && ! DB::table('categories')->where('parent_id', $category->id)->exists()) {
            DB::table('categories')->where('id', $category->id)->delete();
        }

        Schema::table('articles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('audio_id');
            $table->dropColumn(['episode_number', 'season_number', 'explicit']);
        });

        Schema::dropIfExists('podcast_audios');
    }
};
