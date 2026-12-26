<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Commerce COM-32-019: the exact words with which a buyer agreed to get a paid download at once, and when. Only adds. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->text('download_wish')->nullable();
            $table->dateTime('download_wish_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shop_orders', fn (Blueprint $table) => $table->dropColumn(['download_wish', 'download_wish_at']));
    }
};
