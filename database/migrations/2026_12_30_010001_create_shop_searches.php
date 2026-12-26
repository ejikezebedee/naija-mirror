<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What people type into the search of the shop, counted per day and never with a person. Only adds: the previous version of the site keeps working. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_searches', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->string('words', 100);
            $table->unsignedInteger('times')->default(1);
            // Products found the last time, and whether the words were found as typed (not as a slip of the finger).
            $table->unsignedInteger('found')->default(0);
            $table->boolean('exact')->default(false);
            $table->unique(['day', 'words']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_searches');
    }
};
