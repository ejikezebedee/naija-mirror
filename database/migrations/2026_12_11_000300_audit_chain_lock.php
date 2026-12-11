<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One row that every audit write locks (SELECT ... FOR UPDATE) for the length of its database transaction, so writers
 * append to the hash chain one after another even when the audit record is written inside a longer transaction
 * (App\Services\AuditLogger::record).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_chain_locks', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
        });
        DB::table('audit_chain_locks')->insert(['id' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_chain_locks');
    }
};
