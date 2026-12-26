<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Working on orders in the office: hold, colleague, tags and notes. Only adds: the previous version of the site keeps working on this database. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->timestamp('held_at')->nullable()->index();
            $table->string('held_reason', 20)->nullable();
            $table->unsignedBigInteger('assigned_to')->nullable()->index();
        });
        Schema::create('shop_order_tags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('shop_orders')->cascadeOnDelete();
            $table->string('tag', 40)->index();
            $table->timestamp('created_at')->nullable()->index();
            $table->unique(['order_id', 'tag']);
        });
        // Last: the code uses all of it once this one is there (App\Services\Shop\OrderDesk::ready).
        Schema::create('shop_order_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('shop_orders')->cascadeOnDelete();
            // Encrypted.
            $table->text('body');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_order_notes');
        Schema::dropIfExists('shop_order_tags');
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->dropIndex(['held_at']);
            $table->dropIndex(['assigned_to']);
        });
        Schema::table('shop_orders', fn (Blueprint $table) => $table->dropColumn(['held_at', 'held_reason', 'assigned_to']));
    }
};
