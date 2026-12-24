<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Commerce milestone 03. Only adds. A buyer is a reader: both are known by the one-way code of their email address. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reader_profiles', fn (Blueprint $table) => $table->unsignedInteger('epoch')->default(0));
        Schema::create('customer_addresses', function (Blueprint $table) {
            $table->id();
            $table->char('email_hash', 64)->index();
            $table->text('address');
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });
        Schema::create('staff_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('ability', 40);
            $table->dateTime('until')->nullable();
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'ability']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_grants');
        Schema::dropIfExists('customer_addresses');
        Schema::table('reader_profiles', fn (Blueprint $table) => $table->dropColumn('epoch'));
    }
};
