<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per external provider. Credentials are stored encrypted (APP_KEY) and never rendered.
        Schema::create('integrations', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 40)->unique();
            $table->string('status', 20)->default('disconnected');
            $table->text('credentials')->nullable();
            $table->string('property', 255)->nullable();
            $table->string('account_label', 255)->nullable();
            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->date('data_through')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        Schema::create('integration_runs', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 40);
            $table->date('range_start');
            $table->date('range_end');
            $table->string('status', 20);
            $table->unsignedInteger('rows')->default(0);
            $table->text('message')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->index(['provider', 'started_at']);
        });

        Schema::create('search_console_daily', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->char('page_hash', 40);
            $table->text('page');
            $table->unsignedBigInteger('clicks');
            $table->unsignedBigInteger('impressions');
            $table->decimal('ctr', 8, 6);
            $table->decimal('position', 8, 3);
            $table->timestamp('fetched_at');
            $table->unique(['date', 'page_hash']);
            $table->index('date');
        });

        Schema::create('ga4_daily', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->char('page_hash', 40);
            $table->text('page_path');
            $table->unsignedBigInteger('screen_page_views');
            $table->unsignedBigInteger('sessions');
            $table->unsignedBigInteger('active_users');
            $table->unsignedBigInteger('engaged_sessions');
            $table->timestamp('fetched_at');
            $table->unique(['date', 'page_hash']);
            $table->index('date');
        });
    }

    public function down(): void
    {
        foreach (['ga4_daily', 'search_console_daily', 'integration_runs', 'integrations'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
