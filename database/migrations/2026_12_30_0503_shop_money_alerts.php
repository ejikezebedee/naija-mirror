<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Warnings about money for the office, kept until their email left. Only adds: the previous version does not look at it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_money_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('shop_orders')->cascadeOnDelete();
            $table->string('what', 500);
            $table->dateTime('told_at')->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_money_alerts');
    }
};
