<?php

namespace App\Services\Media;

use App\Jobs\TranscodeVideo;
use App\Models\User;
use App\Models\Video;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Video upload, first step (inside the upload request, so it must stay quick):
 *  1. size limit (config media.max_video_kb);
 *  2. content-sniffed type (finfo), independent of the file name: MP4, QuickTime (.mov) or WebM;
 *  3. the file is moved to the private disk and a Video row ("processing") is created;
 *  4. TranscodeVideo does the slow part on the video worker: FFprobe checks (a real video, length and size limits),
 *     the malware scan, the conversion and the poster frame. Problems found there show on the video's page.
 */
class VideoIngestor
{
    /** Sniffed type => [stored extension, FFmpeg demuxer]. */
    public const TYPES = ['video/mp4' => ['mp4', 'mov'], 'video/x-m4v' => ['m4v', 'mov'], 'video/quicktime' => ['mov', 'mov'], 'video/webm' => ['webm', 'matroska']];

    public function __construct(private readonly AuditLogger $audit) {}

    public static function maxBytes(): int
    {
        return (int) config('media.max_video_kb') * 1024;
    }

    public static function maxLabel(): string
    {
        return round(config('media.max_video_kb') / 1024).' MB';
    }

    /** The FFmpeg demuxer for a stored original (from its extension, which came from the sniffed type). */
    public static function formatOf(string $sourcePath): string
    {
        foreach (self::TYPES as [$extension, $format]) {
            if (str_ends_with($sourcePath, '.'.$extension)) {
                return $format;
            }
        }
        throw new \RuntimeException('unknown video source type');
    }

    /** @param string $path absolute path of the reassembled upload; it is moved to the private disk */
    public function accept(string $path, string $originalName, string $title, User $uploader): Video
    {
        clearstatcache(true, $path);
        $size = (int) @filesize($path);
        if ($size <= 0) {
            throw self::fail('The video file is empty. Choose the file again.');
        }
        if ($size > self::maxBytes()) {
            throw self::fail('The video is too large: the limit is '.self::maxLabel().'. Export it at 720p or shorten it, and try again.');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: '';
        $type = self::TYPES[$mime] ?? null;
        if ($type === null) {
            throw self::fail('Only MP4, MOV and WebM videos are accepted, and this file is not one. Export it from your phone or editor as MP4 and upload that.');
        }

        $uuid = (string) Str::uuid();
        $source = 'video-originals/'.$uuid.'.'.$type[0];
        $disk = Storage::disk('local');
        $disk->makeDirectory('video-originals');
        if (! @rename($path, $disk->path($source))) {
            throw self::fail('The video could not be saved on the server. Please try again.');
        }

        $video = Video::create([
            'uuid' => $uuid,
            'title' => mb_substr(trim($title) !== '' ? trim($title) : pathinfo($originalName, PATHINFO_FILENAME), 0, 200) ?: 'Video',
            'original_name' => mb_substr(preg_replace('/[^\pL\pN._ ()-]+/u', '', $originalName) ?: 'video', 0, 200),
            'source_path' => $source,
            'size' => $size,
            'sha256' => (string) hash_file('sha256', $disk->path($source)),
            'scan_status' => 'pending',
            'uploaded_by' => $uploader->id,
        ]);
        TranscodeVideo::dispatch($video->id)->onConnection((string) config('media.video_queue'))->onQueue('video');
        $this->audit->record('video.uploaded', $video, ['size' => $size, 'type' => $mime], $uploader);

        return $video;
    }

    private static function fail(string $message): ValidationException
    {
        return ValidationException::withMessages(['video_file' => $message]);
    }
}
