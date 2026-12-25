<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** More kinds of discounts. Every column starts empty, so the discounts that are there count exactly as before. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_discounts', function (Blueprint $table) {
            $table->boolean('first_order')->default(false);
            $table->json('collections')->nullable();
            // "Buy 2, get 1": the cheapest pieces cost less.
            $table->unsignedSmallInteger('buy_pieces')->nullable();
            $table->unsignedSmallInteger('get_pieces')->nullable();
            $table->unsignedSmallInteger('min_pieces')->nullable();
            $table->string('zone', 10)->nullable();
            // Whether it may count together with others that allow it too.
            $table->boolean('stacks')->default(false);
            // Whether one with any of these rules counts. Its "active" stays off, for the release before does not know the rules and would give it to everybody.
            $table->boolean('counts')->nullable();
        });
        // What each one took off, when several counted for an order. Last: the code asks for this table before it uses anything above.
        Schema::create('shop_order_discounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('shop_orders')->cascadeOnDelete();
            $table->unsignedBigInteger('discount_id')->index();
            $table->string('name', 80);
            $table->unsignedBigInteger('minor');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_order_discounts');
        Schema::table('shop_discounts', function (Blueprint $table) {
            $table->dropColumn(['first_order', 'collections', 'buy_pieces', 'get_pieces', 'min_pieces', 'zone', 'stacks', 'counts']);
        });
    }
};
