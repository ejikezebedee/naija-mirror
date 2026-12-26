<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What lost pieces cost is typed for one line of the stock history. Only adds. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_book_notes', function (Blueprint $table): void {
            $table->unsignedBigInteger('movement_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('shop_book_notes', function (Blueprint $table): void {
            $table->dropIndex(['movement_id']);
        });
        Schema::table('shop_book_notes', function (Blueprint $table): void {
            $table->dropColumn('movement_id');
        });
    }
};
