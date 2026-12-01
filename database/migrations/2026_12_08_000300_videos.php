<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Video studio (enterprise Stage 3C): uploaded videos converted with FFmpeg to web MP4 with a poster frame,
 * caption tracks, editor approval, and "[video:N]" embeds in stories.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('videos', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('title', 200);
            $table->string('caption', 500)->nullable();
            $table->string('credit', 200)->nullable();
            $table->string('original_name', 200);
            $table->string('status', 20)->default('processing')->index();
            $table->string('error', 500)->nullable();
            $table->string('source_path', 255)->nullable();
            $table->string('path', 255)->nullable();
            $table->string('poster_path', 255)->nullable();
            $table->unsignedInteger('duration_seconds')->default(0);
            $table->unsignedSmallInteger('width')->default(0);
            $table->unsignedSmallInteger('height')->default(0);
            $table->unsignedBigInteger('size')->default(0);
            $table->char('sha256', 64)->index();
            $table->string('scan_status', 20);
            $table->boolean('no_speech')->default(false);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('video_captions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('video_id')->constrained()->cascadeOnDelete();
            $table->string('language', 10);
            $table->string('path', 255);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['video_id', 'language']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('video_captions');
        Schema::dropIfExists('videos');
    }
};
