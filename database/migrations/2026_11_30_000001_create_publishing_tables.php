<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('users',function(Blueprint $t){$t->id();$t->string('name');$t->string('email')->unique();$t->string('password');$t->string('role',20)->default('reader');$t->rememberToken();$t->timestamps();});
  Schema::create('categories',function(Blueprint $t){$t->id();$t->foreignId('parent_id')->nullable()->constrained('categories')->restrictOnDelete();$t->string('name');$t->string('slug',100)->unique();$t->text('description');$t->unsignedSmallInteger('position')->default(0);$t->timestamps();});
  Schema::create('articles',function(Blueprint $t){$t->id();$t->foreignId('category_id')->constrained()->restrictOnDelete();$t->foreignId('user_id')->constrained()->restrictOnDelete();$t->string('title',200);$t->string('slug',220)->unique();$t->text('excerpt');$t->longText('body');$t->text('sources')->nullable();$t->text('correction')->nullable();$t->string('kind',20)->default('analysis');$t->string('status',20)->default('draft');$t->string('seo_title',70)->nullable();$t->string('seo_description',170)->nullable();$t->string('illustration',30)->nullable();$t->unsignedInteger('revision')->default(1);$t->boolean('featured')->default(false);$t->boolean('indexable')->default(true);$t->timestamp('publish_at')->nullable();$t->timestamp('content_updated_at')->nullable();$t->timestamps();$t->index(['status','publish_at']);$t->index(['category_id','status','publish_at']);});
  Schema::create('article_revisions',function(Blueprint $t){$t->id();$t->foreignId('article_id')->constrained()->cascadeOnDelete();$t->foreignId('user_id')->constrained()->restrictOnDelete();$t->json('snapshot');$t->timestamps();});
  Schema::create('audit_logs',function(Blueprint $t){$t->id();$t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();$t->string('event',70);$t->string('subject',160);$t->timestamps();$t->index('created_at');});
  Schema::create('article_views',function(Blueprint $t){$t->id();$t->foreignId('article_id')->constrained()->cascadeOnDelete();$t->date('day');$t->unsignedBigInteger('views')->default(0);$t->unique(['article_id','day']);$t->index('day');});
 }
 public function down(): void { foreach(['article_views','audit_logs','article_revisions','articles','categories','users'] as $table) Schema::dropIfExists($table); }
};
