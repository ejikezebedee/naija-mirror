<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Commerce milestone 14: what the shop's staff notes about a buyer. Only adds. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_customer_tags', function (Blueprint $table) {
            $table->id();
            $table->char('email_hash', 64);
            $table->string('tag', 40);
            $table->timestamp('created_at')->nullable()->index();
            $table->unique(['email_hash', 'tag']);
        });
        // Last: the code uses both once this one is there (App\Services\Shop\Care\CustomerFile::ready).
        Schema::create('shop_customer_notes', function (Blueprint $table) {
            $table->id();
            $table->char('email_hash', 64)->index();
            // Encrypted.
            $table->text('body');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_customer_notes');
        Schema::dropIfExists('shop_customer_tags');
    }
};
