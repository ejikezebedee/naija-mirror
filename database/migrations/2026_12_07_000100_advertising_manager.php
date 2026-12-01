<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Advertising manager (Master plan module 14): advertisers, campaigns with scheduling, caps, budgets and
 * contextual targeting, creatives in the standard sizes with approval, daily delivery statistics and
 * invoice records. First-party only: no third-party ad code, no cookies, no personal targeting.
 * Money is integer kobo (1 naira = 100 kobo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('advertisers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 160);
            $table->string('contact_name', 120)->nullable();
            $table->string('contact_email', 190)->nullable();
            $table->string('contact_phone', 40)->nullable();
            $table->text('billing_address')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('ad_campaigns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('advertiser_id')->constrained()->restrictOnDelete();
            $table->string('name', 160);
            $table->string('status', 20)->default('draft');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->json('placements')->nullable();
            $table->json('section_ids')->nullable();
            $table->json('tag_ids')->nullable();
            $table->unsignedBigInteger('impression_cap')->nullable();
            $table->unsignedInteger('daily_cap')->nullable();
            $table->unsignedSmallInteger('frequency_cap')->nullable();
            $table->unsignedSmallInteger('weight')->default(1);
            $table->string('pricing', 10)->default('cpm');
            $table->unsignedBigInteger('rate_kobo')->default(0);
            $table->unsignedBigInteger('budget_kobo')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->timestamps();
            $table->index(['status', 'starts_at', 'ends_at']);
        });

        Schema::create('ad_creatives', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained('ad_campaigns')->cascadeOnDelete();
            $table->string('name', 160);
            $table->string('size', 12);
            $table->foreignId('media_id')->constrained('media')->restrictOnDelete();
            $table->string('click_url', 2048);
            $table->string('status', 20)->default('pending');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->timestamps();
            $table->index(['campaign_id', 'status']);
        });

        Schema::create('ad_stats_daily', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->foreignId('creative_id')->constrained('ad_creatives')->cascadeOnDelete();
            $table->unsignedBigInteger('campaign_id');
            $table->string('slot', 40);
            $table->unsignedBigInteger('impressions')->default(0);
            $table->unsignedBigInteger('clicks')->default(0);
            $table->unique(['day', 'creative_id', 'slot']);
            $table->index(['campaign_id', 'day']);
        });

        // Views per (hashed) reader per campaign per day, for frequency caps. Deleted after two days.
        Schema::create('ad_frequency', function (Blueprint $table) {
            $table->date('day');
            $table->char('visitor', 40);
            $table->unsignedBigInteger('campaign_id');
            $table->unsignedInteger('views')->default(0);
            $table->primary(['day', 'visitor', 'campaign_id']);
        });

        Schema::create('ad_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('number', 30)->unique();
            $table->foreignId('advertiser_id')->constrained()->restrictOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained('ad_campaigns')->nullOnDelete();
            $table->date('period_from')->nullable();
            $table->date('period_to')->nullable();
            $table->string('description', 300);
            $table->unsignedBigInteger('amount_kobo');
            $table->decimal('vat_percent', 5, 2)->default(0);
            $table->string('currency', 3)->default('NGN');
            $table->string('status', 12)->default('draft');
            $table->date('issued_on')->nullable();
            $table->date('due_on')->nullable();
            $table->date('paid_on')->nullable();
            $table->string('payment_reference', 120)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'issued_on']);
        });
    }

    public function down(): void
    {
        foreach (['ad_invoices', 'ad_frequency', 'ad_stats_daily', 'ad_creatives', 'ad_campaigns', 'advertisers'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
