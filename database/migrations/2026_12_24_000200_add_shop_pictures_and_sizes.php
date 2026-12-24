<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The other sides of a product, its measurements, its facts and a sample of a song. Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->json('pictures')->nullable();
            $table->json('size_guide')->nullable();
            $table->text('details')->nullable();
            $table->string('sample_path')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['pictures', 'size_guide', 'details', 'sample_path']));
    }
};
