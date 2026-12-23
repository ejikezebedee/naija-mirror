<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Who a member is at the payment company (needed to match renewals and to stop them), and the checkout of an order. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->string('provider', 30)->nullable();
            $table->string('provider_customer', 100)->nullable();
            $table->unsignedBigInteger('provider_customer_id')->nullable();
            $table->dateTime('renewal_stopped_at')->nullable();
            $table->index(['provider', 'provider_customer']);
        });
        Schema::table('membership_orders', fn (Blueprint $table) => $table->string('checkout_url', 500)->nullable());
    }

    public function down(): void
    {
        Schema::table('membership_orders', fn (Blueprint $table) => $table->dropColumn('checkout_url'));
        Schema::table('memberships', function (Blueprint $table) {
            $table->dropIndex(['provider', 'provider_customer']);
            $table->dropColumn(['provider', 'provider_customer', 'provider_customer_id', 'renewal_stopped_at']);
        });
    }
};
