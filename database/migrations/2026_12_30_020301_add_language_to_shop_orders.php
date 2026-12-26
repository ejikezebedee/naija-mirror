<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Commerce milestone 17: the language in which the buyer read the shop, for the emails about the order. Only adds. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_orders', fn (Blueprint $table) => $table->string('language', 8)->nullable());
    }

    public function down(): void
    {
        Schema::table('shop_orders', fn (Blueprint $table) => $table->dropColumn('language'));
    }
};
