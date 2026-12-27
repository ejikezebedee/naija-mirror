<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When the office was last told of each kind of trouble. Only adds: the previous version of the site keeps working on this database. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('office_alerts', function (Blueprint $table) {
            $table->string('kind', 20)->primary();
            $table->dateTime('told_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('office_alerts');
    }
};
