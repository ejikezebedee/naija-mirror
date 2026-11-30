<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property \Illuminate\Support\Carbon|null $confirm_sent_at
 * @property \Illuminate\Support\Carbon|null $confirmed_at
 * @property \Illuminate\Support\Carbon|null $unsubscribed_at
 */
class NewsletterSubscriber extends Model
{
    protected $fillable = ['email', 'status', 'confirm_token_hash', 'confirm_sent_at', 'confirmed_at', 'unsubscribed_at', 'consent_text', 'source'];

    protected $hidden = ['confirm_token_hash'];

    protected function casts(): array
    {
        return ['confirm_sent_at' => 'datetime', 'confirmed_at' => 'datetime', 'unsubscribed_at' => 'datetime'];
    }

    public static function hashEmail(string $email): string
    {
        // Keyed so the stored hashes cannot be reversed with a dictionary of addresses. Rotating APP_KEY invalidates them.
        return hash_hmac('sha256', mb_strtolower(trim($email)), (string) config('app.key'));
    }
}
