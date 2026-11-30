<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A message sent through the public contact form. Stored in the newsroom inbox (Admin → Enquiries);
 * nothing is emailed, so the message only leaves the database when staff open it.
 */
class Enquiry extends Model
{
    public const CATEGORIES = [
        'news_tip' => 'News tip',
        'editorial' => 'Editorial enquiry',
        'corrections' => 'Corrections / right of reply',
        'advertising' => 'Advertising / partnerships',
        'privacy' => 'Privacy request',
        'technical' => 'Technical issue',
        'general' => 'General enquiry',
    ];

    /** Categories where we cannot act without a way to reply. */
    public const EMAIL_REQUIRED = ['advertising', 'privacy'];

    public const STATUSES = [
        'new' => 'New',
        'in_progress' => 'In progress',
        'closed' => 'Closed',
        'spam' => 'Spam',
    ];

    protected $fillable = ['reference', 'category', 'name', 'email', 'subject', 'message', 'article_url', 'status', 'internal_note', 'fingerprint', 'handled_by', 'closed_at'];

    protected function casts(): array
    {
        return ['closed_at' => 'datetime'];
    }

    /** A short reference the sender can quote, e.g. NM-7KQ4T2WX. No ambiguous characters. */
    public static function newReference(): string
    {
        do {
            $code = 'NM-'.substr(str_replace(['0', 'O', '1', 'I', 'L'], '', strtoupper(Str::random(24))), 0, 8);
        } while (strlen($code) !== 11 || static::query()->where('reference', $code)->exists());

        return $code;
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category] ?? $this->category;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    /** The article link, only when it points to this website (others are shown as plain text). */
    public function internalArticleUrl(): ?string
    {
        if ($this->article_url === null) {
            return null;
        }
        $host = parse_url($this->article_url, PHP_URL_HOST);
        $scheme = parse_url($this->article_url, PHP_URL_SCHEME);

        return $scheme === 'https' && $host === parse_url((string) config('app.url'), PHP_URL_HOST) ? $this->article_url : null;
    }

    /** @param Builder<Enquiry> $query */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', ['new', 'in_progress']);
    }

    /** @return BelongsTo<User, $this> */
    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }
}
