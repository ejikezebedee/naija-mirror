<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Commerce section 24: files with the products for other sites, each off until the owner turns it on. Only adds new tables. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_channels', function (Blueprint $table) {
            $table->id();
            $table->string('key', 20)->unique();
            $table->boolean('is_on')->default(false);
            // Part of the address, so only who got it from the owner can read the file.
            $table->string('token', 64);
            $table->char('currency', 3);
            // The last time somebody read it at its address.
            $table->dateTime('read_at')->nullable();
            $table->timestamps();
        });
        Schema::create('shop_channel_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('channel_id')->constrained('shop_channels')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->boolean('left_out')->default(false);
            // The owner's own words for this channel; empty: those of the product.
            $table->string('title', 150)->nullable();
            $table->text('description')->nullable();
            $table->timestamps();
            $table->unique(['channel_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_channel_products');
        Schema::dropIfExists('shop_channels');
    }
};
