<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The shop's books. Only adds: an older release does not know these tables. The code asks for shop_book_lines, so it comes last. */
    public function up(): void
    {
        // One row for every closed month, and the row "0000-00" that every booking locks first.
        Schema::create('shop_book_months', function (Blueprint $table) {
            $table->id();
            $table->char('month', 7)->unique();
            $table->dateTime('closed_at')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
        });
        // What the owner types: advertising, a payment to a supplier, what the bank took back.
        Schema::create('shop_book_notes', function (Blueprint $table) {
            $table->id();
            $table->uuid('form')->unique();
            $table->string('kind', 20);
            $table->date('day');
            $table->char('currency', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->string('about', 200)->nullable();
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->unsignedBigInteger('item_id')->nullable()->index();
            $table->unsignedInteger('quantity')->nullable();
            $table->unsignedBigInteger('product_id')->nullable()->index();
            $table->unsignedBigInteger('purchase_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->dateTime('withdrawn_at')->nullable();
            $table->unsignedBigInteger('withdrawn_by')->nullable();
            $table->timestamps();
            $table->index(['kind', 'day']);
        });
        // Which purchase the pieces of an order came from, so each bought piece is counted once.
        Schema::create('shop_cost_parts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('item_id')->nullable()->index();
            $table->unsignedBigInteger('movement_id')->nullable()->index();
            $table->unsignedBigInteger('purchase_line_id')->index();
            // Below zero when pieces came back.
            $table->integer('quantity');
            $table->unsignedBigInteger('unit_minor')->nullable();
            $table->char('currency', 3);
            $table->dateTime('created_at');
        });
        Schema::create('shop_bookings', function (Blueprint $table) {
            $table->id();
            // What it is about ("sale:12"), and which try: a corrected booking gets the next number.
            $table->string('source', 80);
            $table->unsignedInteger('version')->default(1);
            $table->string('kind', 20);
            $table->char('currency', 3);
            $table->date('happened_on');
            // The day in the books: later than the day it happened when that month was closed.
            $table->date('booked_on')->index();
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->unsignedBigInteger('reverses_id')->nullable()->unique();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->char('hash', 64);
            $table->dateTime('created_at');
            $table->unique(['source', 'version']);
        });
        Schema::create('shop_book_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->constrained('shop_bookings')->restrictOnDelete();
            $table->string('account', 20)->index();
            $table->unsignedBigInteger('debit_minor')->default(0);
            $table->unsignedBigInteger('credit_minor')->default(0);
            $table->unsignedBigInteger('item_id')->nullable()->index();
            $table->unsignedBigInteger('product_id')->nullable()->index();
            // How many pieces the cost is for; below zero when a booking is taken back.
            $table->integer('quantity')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['shop_book_lines', 'shop_bookings', 'shop_cost_parts', 'shop_book_notes', 'shop_book_months'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
