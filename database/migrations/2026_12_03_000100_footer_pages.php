<?php

use App\Support\PublisherPages;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Footer pages: revision history for publisher settings, the reader enquiry inbox, and the
 * standard page texts copied into settings that are still empty (existing text is never touched).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('setting_revisions', function (Blueprint $table) {
            $table->id();
            $table->string('key', 80);
            // The value as it was BEFORE the change recorded by this row.
            $table->json('value')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->index(['key', 'id']);
        });

        Schema::create('enquiries', function (Blueprint $table) {
            $table->id();
            $table->char('reference', 11)->unique();
            $table->string('category', 30);
            $table->string('name', 100)->nullable();
            $table->string('email', 255)->nullable();
            $table->string('subject', 160);
            $table->text('message');
            $table->string('article_url', 500)->nullable();
            // new | in_progress | closed | spam
            $table->string('status', 20)->default('new');
            $table->text('internal_note')->nullable();
            // Daily-rotating pseudonymous code for abuse handling; the IP address itself is not stored.
            $table->char('fingerprint', 64)->nullable();
            $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
            $table->index(['category', 'status']);
            $table->index('closed_at');
        });

        PublisherPages::installDefaults();
    }

    public function down(): void
    {
        // Removes only texts that are still exactly the standard text; edited texts stay.
        PublisherPages::removeUnchangedDefaults();

        Schema::dropIfExists('enquiries');
        Schema::dropIfExists('setting_revisions');
    }
};
