<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Commerce milestone 05. Only adds. product_collections comes last: when it is there, everything else is (Product::hasCatalogue). */
return new class extends Migration
{
    private const COLUMNS = ['collection_id', 'summary', 'colour', 'barcode', 'tags', 'specs', 'design_preview', 'publish_at', 'archived_at'];

    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedBigInteger('collection_id')->nullable()->index();
            $table->string('summary', 200)->nullable();
            $table->string('colour', 60)->nullable();
            $table->string('barcode', 14)->nullable();
            $table->json('tags')->nullable();
            $table->json('specs')->nullable();
            $table->boolean('design_preview')->default(false);
            $table->dateTime('publish_at')->nullable()->index();
            $table->dateTime('archived_at')->nullable();
        });
        // No T-shirt has been printed yet, so every picture so far is a design. The owner takes the note away when real photos are there.
        DB::table('products')->where('type', 'clothing')->update(['design_preview' => true]);
        Schema::create('product_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('fields');
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('product_collections', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('slug', 160)->unique();
            $table->string('slogan', 200)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_collections');
        Schema::dropIfExists('product_changes');
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['collection_id']);
            $table->dropIndex(['publish_at']);
            $table->dropColumn(self::COLUMNS);
        });
    }
};
