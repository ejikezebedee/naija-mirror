<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Passkeys (enterprise Stage 3D): WebAuthn credentials for phishing-resistant sign-in. Each user gets a random,
 * opaque WebAuthn user handle; each passkey stores the verified credential record (public key, counter, flags).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('webauthn_handle', 64)->nullable()->unique();
        });

        Schema::create('passkeys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->char('credential_hash', 64)->unique();
            $table->text('credential_id');
            $table->longText('record');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('passkeys');
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['webauthn_handle']);
            $table->dropColumn('webauthn_handle');
        });
    }
};
