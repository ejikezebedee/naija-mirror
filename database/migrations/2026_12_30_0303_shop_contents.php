<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What the office writes in the shop, every version kept. Only adds: the previous version of the site keeps working on this database. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_contents', function (Blueprint $table) {
            $table->id();
            // bar, front, collection-7 or page-its-address (App\Services\Shop\Contents).
            $table->string('spot', 180);
            $table->json('content');
            // Neither date: the draft. Only the first: on show. Both: an earlier version.
            $table->timestamp('published_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->unsignedInteger('edits')->default(0);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['spot', 'published_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_contents');
    }
};
