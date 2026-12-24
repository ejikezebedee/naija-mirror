<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The shop's own checkout. Additive. Buyers' names and addresses are stored encrypted; no card details: those stay with
 * the payment company.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->json('options')->nullable();
            $table->unsignedInteger('stock')->nullable();
            $table->string('file_path')->nullable();
            $table->string('file_name', 200)->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
        });
        Schema::create('shop_orders', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('status', 10)->default('pending')->index();
            $table->char('currency', 3);
            $table->unsignedBigInteger('items_minor');
            $table->unsignedBigInteger('delivery_minor')->default(0);
            $table->unsignedBigInteger('amount_minor');
            $table->char('email_hash', 64)->index();
            $table->text('email');
            $table->boolean('needs_delivery')->default(false);
            $table->text('delivery')->nullable();
            $table->string('provider', 30);
            $table->string('provider_reference', 190)->nullable();
            $table->string('checkout_url', 500)->nullable();
            $table->boolean('oversold')->default(false);
            $table->dateTime('paid_at')->nullable()->index();
            $table->dateTime('receipt_sent_at')->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->string('tracking', 200)->nullable();
            $table->dateTime('refunded_at')->nullable();
            $table->timestamps();
            $table->unique(['provider', 'provider_reference']);
        });
        Schema::create('shop_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('shop_orders')->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('name', 160);
            $table->string('option', 40)->nullable();
            $table->unsignedSmallInteger('quantity');
            $table->unsignedBigInteger('unit_minor');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_order_items');
        Schema::dropIfExists('shop_orders');
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['options', 'stock', 'file_path', 'file_name', 'file_size']));
    }
};
