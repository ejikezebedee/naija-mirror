<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Breaking news (Master plan module 04): short site-wide alerts with an expiry, posted by editors. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('breaking_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('headline', 160);
            $table->string('level', 12)->default('breaking');
            $table->foreignId('article_id')->nullable()->constrained()->nullOnDelete();
            $table->string('url', 500)->nullable();
            $table->timestamp('starts_at');
            $table->timestamp('expires_at');
            $table->timestamp('ended_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['expires_at', 'ended_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('breaking_alerts');
    }
};
