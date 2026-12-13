<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accountability tracker (audit brief of 2026-12-13, item 12): a public project records what was promised and where,
 * and the document behind its money figures. Amounts are shown to readers only when that document is recorded
 * (PublicProject::amountsVerified). Adds nullable columns only: no existing row changes, and down() drops them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('public_projects', function (Blueprint $table) {
            $table->text('promise_text')->nullable()->after('contractor');
            $table->string('promise_source_url', 2048)->nullable()->after('promise_text');
            $table->string('amount_source_url', 2048)->nullable()->after('spent_ngn');
        });
    }

    public function down(): void
    {
        Schema::table('public_projects', function (Blueprint $table) {
            $table->dropColumn(['promise_text', 'promise_source_url', 'amount_source_url']);
        });
    }
};
