<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('newsletter_subscribers', function (Blueprint $table) {
            $table->id();
            $table->string('email', 255)->unique();
            // pending | confirmed | unsubscribed
            $table->string('status', 20)->default('pending');
            $table->char('confirm_token_hash', 64)->nullable()->unique();
            $table->timestamp('confirm_sent_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('unsubscribed_at')->nullable();
            $table->string('consent_text', 500);
            $table->string('source', 60)->default('website');
            $table->timestamps();
            $table->index('status');
        });

        // Hashed addresses that must never be mailed again (complaints, hard bounces, requests).
        Schema::create('newsletter_suppressions', function (Blueprint $table) {
            $table->id();
            $table->char('email_hash', 64)->unique();
            $table->string('reason', 60);
            $table->timestamps();
        });

        Schema::create('comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('article_id')->constrained()->cascadeOnDelete();
            $table->string('display_name', 60);
            $table->text('body');
            // pending | approved | rejected
            $table->string('status', 20)->default('pending');
            $table->char('fingerprint', 64)->nullable();
            $table->foreignId('moderated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('moderated_at')->nullable();
            $table->timestamps();
            $table->index(['article_id', 'status', 'created_at']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('ad_placements', function (Blueprint $table) {
            $table->id();
            $table->string('key', 60)->unique();
            $table->string('label', 120);
            $table->boolean('enabled')->default(false);
            $table->foreignId('media_id')->nullable()->constrained('media')->nullOnDelete();
            $table->string('link_url', 2048)->nullable();
            $table->string('sponsor', 160)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['ad_placements', 'comments', 'newsletter_suppressions', 'newsletter_subscribers'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
