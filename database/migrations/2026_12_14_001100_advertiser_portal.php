<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Advertiser portal (owner brief 2026-12-14): advertisers' own sign-in accounts (by single-use invitation from
 * commercial staff), where a campaign was booked (staff screen or portal), and advertisers' requests for sponsored
 * articles (turned into drafts by editors through ArticleWorkflow; never published by the advertiser).
 */
return new class extends Migration
{
    public function up(): void
    {
        // One person belongs to one advertiser; an advertiser may have several people.
        Schema::create('advertiser_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('advertiser_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('advertiser_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('advertiser_id')->constrained()->cascadeOnDelete();
            $table->string('email', 190);
            $table->char('token_hash', 64)->unique();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['advertiser_id', 'accepted_at']);
        });

        Schema::table('ad_campaigns', function (Blueprint $table) {
            // 'staff' (booked in the advertising manager) or 'portal' (booked by the advertiser).
            $table->string('source', 10)->default('staff')->after('status');
            // Who paused it: an advertiser may resume only a pause made by their own company, never one by staff.
            $table->foreignId('paused_by')->nullable()->after('rejection_reason')->constrained('users')->nullOnDelete();
            // The advertiser's own notes, kept apart from staff's internal `notes` (order number, special terms), which
            // advertisers never see and cannot change; existing notes stay internal.
            $table->text('advertiser_notes')->nullable()->after('notes');
        });

        Schema::create('sponsored_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('advertiser_id')->constrained()->restrictOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained('ad_campaigns')->nullOnDelete();
            $table->string('title', 200);
            $table->text('body');
            $table->string('link_url', 2048)->nullable();
            $table->text('notes')->nullable();
            // submitted, drafted (an editor made the draft), declined, withdrawn
            $table->string('status', 12)->default('submitted');
            $table->foreignId('article_id')->nullable()->constrained('articles')->nullOnDelete();
            $table->string('decline_reason', 500)->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sponsored_requests');
        Schema::table('ad_campaigns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('paused_by');
            $table->dropColumn(['source', 'advertiser_notes']);
        });
        Schema::dropIfExists('advertiser_invitations');
        Schema::dropIfExists('advertiser_users');
    }
};
