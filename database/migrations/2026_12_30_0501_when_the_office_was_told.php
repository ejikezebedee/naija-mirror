<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the office heard of a paid order. "Due" is written with the payment, "told" when the email left; the email is tried
 * again only for an order that is due. Orders that were there before, or that the earlier version of the site records, are never
 * due, so they cause no late email. Only adds: the previous version of the site keeps working on this database.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->dateTime('office_due_at')->nullable();
            $table->dateTime('office_told_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shop_orders', fn (Blueprint $table) => $table->dropColumn(['office_due_at', 'office_told_at']));
    }
};
