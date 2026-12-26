<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Where a reader is signed in: only the kind of browser and system, and the day it was last used. */
    public function up(): void
    {
        Schema::create('reader_devices', function (Blueprint $table) {
            $table->id();
            $table->string('email_hash', 64)->index();
            $table->string('token', 64)->unique();
            $table->string('name', 60);
            $table->timestamp('created_at')->nullable();
            $table->date('seen_on')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reader_devices');
    }
};
