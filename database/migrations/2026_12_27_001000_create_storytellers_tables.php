<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The Storytellers room (/storytellers): people and the stories they tell. Additive: no existing table changes. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storytellers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('slug', 100)->unique();
            $table->string('place', 120)->nullable();
            $table->text('about')->nullable();
            $table->foreignId('portrait_media_id')->nullable()->constrained('media')->nullOnDelete();
            $table->string('portrait_path', 120)->nullable(); // private disk, while readers cannot open this person's page
            $table->foreignId('portrait_by')->nullable()->constrained('users')->nullOnDelete(); // as picture_by below
            $table->string('status', 20)->default('shown'); // shown, hidden
            $table->boolean('from_reader')->default(false); // came with a reader's story: goes with the last story
            $table->timestamp('empty_since')->nullable(); // the office made this person, and there is no story now
            $table->timestamps();
        });

        // Files that must still be deleted, and files that are being made. A line goes when its files are gone or in use.
        Schema::create('storyteller_leftovers', function (Blueprint $table) {
            $table->id();
            $table->string('disk', 20); // public, local, card
            $table->string('path', 160)->index(); // so that a change locks its own lines only
            $table->timestamp('created_at')->nullable();
            $table->timestamp('making_until')->nullable(); // a file that is being made: left behind if it is still here then
        });

        // Created last: the site asks for this one before it uses either (App\Support\Tables).
        Schema::create('storyteller_stories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('storyteller_id')->nullable()->constrained('storytellers')->restrictOnDelete();
            // Who tells it, until the office has put the story with a storyteller.
            $table->string('name', 120)->nullable();
            $table->string('place', 120)->nullable();
            $table->string('title', 200)->default('');
            $table->string('slug', 100)->nullable();
            $table->string('summary', 400)->nullable();
            $table->mediumText('body')->nullable();
            $table->string('kind', 20)->default('life');
            $table->string('language', 10)->default('en');
            $table->string('picture_path', 120)->nullable(); // private disk, while readers cannot open the story
            $table->foreignId('picture_media_id')->nullable()->constrained('media')->nullOnDelete();
            // Who in the office added the picture, until a second person approved it; empty for a reader's own.
            $table->foreignId('picture_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('picture_alt', 300)->nullable();
            $table->string('picture_credit', 200)->nullable();
            $table->string('youtube_id', 20)->nullable();
            $table->string('status', 20)->default('draft'); // draft, waiting, published, refused, removed
            $table->timestamp('published_at')->nullable();
            $table->boolean('from_reader')->default(false);
            $table->text('email')->nullable(); // encrypted
            $table->char('email_hash', 64)->nullable()->index(); // keyed code of it (NewsletterSubscriber::hashEmail), to find a sender's other stories
            $table->timestamp('agreed_at')->nullable(); // may be published, and it is their own story
            $table->timestamp('adult_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('off_since')->nullable(); // a reader's story that was on the site and is not now
            $table->char('gone_key', 64)->nullable()->index(); // a removed story's old address, as a code only
            $table->timestamps();

            $table->unique(['storyteller_id', 'slug']);
            $table->index(['status', 'published_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storyteller_stories');
        Schema::dropIfExists('storyteller_leftovers');
        Schema::dropIfExists('storytellers');
    }
};
