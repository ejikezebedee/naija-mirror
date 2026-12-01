<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * An uploaded video. Lifecycle: processing (FFmpeg converts it to web MP4 with a poster frame) → ready or failed.
 * A ready video appears in stories ("[video:ID]") only once an editor has approved it and it has captions or is
 * marked as having no speech.
 *
 * @property int $id
 * @property string $uuid
 * @property string $title
 * @property string|null $caption
 * @property string|null $credit
 * @property string $original_name
 * @property string $status
 * @property string|null $error
 * @property string|null $source_path
 * @property string|null $path
 * @property string|null $poster_path
 * @property int $duration_seconds
 * @property int $width
 * @property int $height
 * @property int $size
 * @property string $sha256
 * @property string $scan_status
 * @property bool $no_speech
 * @property int|null $uploaded_by
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property Carbon|null $processed_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, VideoCaption> $captions
 */
class Video extends Model
{
    public const STATUSES = ['processing' => 'Checking and converting', 'ready' => 'Ready', 'failed' => 'Failed'];

    /** Caption languages offered in the newsroom. */
    public const LANGUAGES = ['en' => 'English', 'pcm' => 'Naijá (Pidgin)', 'yo' => 'Yorùbá', 'ha' => 'Hausa', 'ig' => 'Igbo', 'fr' => 'Français'];

    protected $fillable = ['uuid', 'title', 'caption', 'credit', 'original_name', 'source_path', 'duration_seconds', 'width', 'height',
        'size', 'sha256', 'scan_status', 'uploaded_by'];

    protected $hidden = ['source_path'];

    protected function casts(): array
    {
        return ['no_speech' => 'boolean', 'approved_at' => 'datetime', 'processed_at' => 'datetime',
            'duration_seconds' => 'integer', 'width' => 'integer', 'height' => 'integer', 'size' => 'integer'];
    }

    /** @return HasMany<VideoCaption, $this> */
    public function captions(): HasMany
    {
        return $this->hasMany(VideoCaption::class)->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function isReady(): bool
    {
        return $this->status === 'ready' && $this->path !== null;
    }

    public function isApproved(): bool
    {
        return $this->approved_at !== null;
    }

    public function hasAccessibleAudio(): bool
    {
        return $this->no_speech || $this->captions->isNotEmpty();
    }

    /** Shown in stories: converted, approved by an editor, and captioned (or without speech). */
    public function embeddable(): bool
    {
        return $this->isReady() && $this->isApproved() && $this->hasAccessibleAudio();
    }

    /** What still stands between this video and a story, in the newsroom's words. */
    public function missing(): ?string
    {
        return match (true) {
            $this->status === 'processing' => 'still converting',
            $this->status === 'failed' => 'conversion failed',
            ! $this->hasAccessibleAudio() => 'needs captions (or "no speech")',
            ! $this->isApproved() => 'waiting for an editor to approve it',
            default => null,
        };
    }

    public function url(): ?string
    {
        return $this->path ? Storage::disk('public')->url($this->path) : null;
    }

    public function posterUrl(): ?string
    {
        return $this->poster_path ? Storage::disk('public')->url($this->poster_path) : null;
    }

    public function durationLabel(): string
    {
        $s = $this->duration_seconds;

        return $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
    }

    public function embedCode(): string
    {
        return '[video:'.$this->id.']';
    }
}
