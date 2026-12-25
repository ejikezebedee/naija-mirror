<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Commerce milestone 10. Only adds two tables: the previous version of the site keeps working on this database. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_attempts', function (Blueprint $table) {
            $table->id();
            // An unpaid order is deleted after 30 days, with its tries.
            $table->foreignId('order_id')->constrained('shop_orders')->cascadeOnDelete();
            $table->unsignedSmallInteger('number');
            $table->string('provider', 30);
            $table->string('reference', 190);
            $table->string('state', 10)->index();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('page', 500)->nullable();
            // What the payment company says about it.
            $table->string('provider_id', 40)->nullable()->index();
            $table->string('channel', 30)->nullable();
            $table->unsignedBigInteger('fee_minor')->nullable();
            $table->string('problem', 20)->nullable()->index();
            $table->string('dispute', 10)->nullable()->index();
            $table->dateTime('looked_at')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->timestamps();
            $table->unique(['order_id', 'number']);
            $table->unique(['provider', 'reference']);
        });
        // Last: the code uses both once this one is there (App\Services\Shop\Payments\Attempts::ready).
        Schema::create('shop_refunds', function (Blueprint $table) {
            $table->id();
            // Its number at the payment company, which takes the same one only once.
            $table->uuid()->unique();
            // Records of money: neither the order nor the payment can be deleted under them.
            $table->foreignId('order_id')->constrained('shop_orders')->restrictOnDelete();
            $table->foreignId('attempt_id')->constrained('payment_attempts')->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('reason', 200)->nullable();
            $table->string('state', 10)->index();
            $table->string('problem', 20)->nullable()->index();
            $table->boolean('extra')->default(false);
            $table->boolean('by_hand')->default(false);
            $table->boolean('put_back')->default(false);
            $table->string('provider_id', 40)->nullable();
            $table->foreignId('asked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('done_at')->nullable()->index();
            $table->dateTime('told_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_refunds');
        Schema::dropIfExists('payment_attempts');
    }
};
