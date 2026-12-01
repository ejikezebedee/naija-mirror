<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A WebVTT caption track for a video (one per language), rebuilt cue by cue on upload.
 *
 * @property int $id
 * @property int $video_id
 * @property string $language
 * @property string $path
 * @property int|null $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Video $video
 */
class VideoCaption extends Model
{
    protected $fillable = ['video_id', 'language', 'path', 'created_by'];

    /** @return BelongsTo<Video, $this> */
    public function video(): BelongsTo
    {
        return $this->belongsTo(Video::class);
    }

    public function label(): string
    {
        return Video::LANGUAGES[$this->language] ?? $this->language;
    }
}
