<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Visitors who asked for one email when a sold-out size is back. Only adds: the previous version of the site keeps working on this database. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_restock_wishes', function (Blueprint $table) {
            $table->id();
            $table->string('email_hash', 64);
            // Encrypted: the email that says it is back needs the address.
            $table->text('email');
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            // The size, empty for a product without sizes. "m" and "M" are two sizes, as in products.options.
            $option = $table->string('option', 40)->default('');
            if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                $option->collation('utf8mb4_bin');
            }
            $table->string('language', 5)->nullable();
            // The exact words the visitor said yes to, and when.
            $table->string('consent', 300);
            $table->string('token_hash', 64)->unique();
            // The same for all wishes of one address: the link that stops them all.
            $table->string('stop_key', 64)->index();
            $table->dateTime('asked_at');
            $table->dateTime('confirmed_at')->nullable()->index();
            // Written before the email leaves, so that two runs never send it twice.
            $table->dateTime('told_at')->nullable();
            $table->dateTime('failed_at')->nullable();
            $table->unsignedTinyInteger('tries')->default(0);
            $table->unique(['email_hash', 'product_id', 'option']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_restock_wishes');
    }
};
