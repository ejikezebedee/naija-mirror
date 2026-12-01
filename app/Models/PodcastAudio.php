<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * An uploaded podcast audio file (MP3 or M4A). Stored on the public disk under an unguessable UUID directory and
 * served by nginx directly, so browsers and podcast apps can seek with HTTP Range requests. Files are never
 * replaced in place: a new upload is a new row, so an approval bound to `articles.audio_id` covers exact bytes.
 *
 * @property int $id
 * @property string $uuid
 * @property string $path
 * @property string $original_name
 * @property string $mime
 * @property int $size
 * @property int|null $duration_seconds
 * @property string $sha256
 * @property string $scan_status
 * @property string|null $scan_detail
 * @property int $uploaded_by
 */
class PodcastAudio extends Model
{
    /** Sniffed MIME types accepted for upload => stored MIME type and file extension. */
    public const FORMATS = [
        'audio/mpeg' => ['mime' => 'audio/mpeg', 'extension' => 'mp3', 'label' => 'MP3'],
        'audio/mp4' => ['mime' => 'audio/mp4', 'extension' => 'm4a', 'label' => 'M4A'],
        'audio/x-m4a' => ['mime' => 'audio/mp4', 'extension' => 'm4a', 'label' => 'M4A'],
    ];

    protected $table = 'podcast_audios';

    protected $fillable = ['uuid', 'path', 'original_name', 'mime', 'size', 'duration_seconds', 'sha256', 'scan_status', 'scan_detail', 'uploaded_by'];

    protected function casts(): array
    {
        return ['size' => 'integer', 'duration_seconds' => 'integer'];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function url(): string
    {
        return Storage::disk('public')->url($this->path);
    }

    public function formatLabel(): string
    {
        return $this->mime === 'audio/mpeg' ? 'MP3' : 'M4A';
    }

    /** "42 min" / "1 h 05 min" / "45 sec" for readers. */
    public function durationLabel(): string
    {
        $seconds = (int) $this->duration_seconds;
        if ($seconds <= 0) {
            return '';
        }
        if ($seconds < 60) {
            return $seconds.' sec';
        }
        $minutes = intdiv($seconds + 30, 60);

        return $minutes >= 60 ? intdiv($minutes, 60).' h '.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT).' min' : $minutes.' min';
    }

    /** HH:MM:SS for podcast apps (itunes:duration accepts seconds or HH:MM:SS; seconds are used in the feed). */
    public function clockDuration(): string
    {
        $s = (int) $this->duration_seconds;

        return sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60);
    }

    /** ISO 8601 duration for schema.org (PT1H2M3S). */
    public function isoDuration(): ?string
    {
        $s = (int) $this->duration_seconds;
        if ($s <= 0) {
            return null;
        }

        return 'PT'.(intdiv($s, 3600) ? intdiv($s, 3600).'H' : '').(intdiv($s % 3600, 60) ? intdiv($s % 3600, 60).'M' : '').(($s % 60) ? ($s % 60).'S' : '');
    }

    public function sizeLabel(): string
    {
        return $this->size >= 1048576 ? round($this->size / 1048576, 1).' MB' : max(1, (int) round($this->size / 1024)).' KB';
    }
}
