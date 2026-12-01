<?php

namespace App\Services\Media;

use App\Models\PodcastAudio;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Podcast audio upload pipeline:
 *  1. size limit (config media.max_audio_kb);
 *  2. content-sniffed MIME (finfo), independent of the file name: MP3 (audio/mpeg) or M4A (audio/mp4, audio/x-m4a);
 *  3. the file must parse as that format (getID3) with a duration and no video track;
 *  4. the same bytes already stored (sha256) are reused instead of stored twice, when the uploader may use that
 *     copy (own upload, or media.approve); otherwise a separate copy owned by the uploader is stored;
 *  5. malware scan, with the same rules as images: infected = refused and audited; scanner unavailable = only
 *     accepted when MEDIA_ALLOW_UNSCANNED is true; any other scanner failure = refused;
 *  6. stored on the public disk under an unguessable UUID directory (served by nginx with Range support).
 *
 * Messages are written for a non-technical editor: what went wrong and what to do.
 */
class AudioIngestor
{
    /** getID3 file formats that match each stored MIME type. */
    private const PARSED_FORMATS = ['audio/mpeg' => ['mp3'], 'audio/mp4' => ['mp4', 'quicktime']];

    public function __construct(private readonly MalwareScanner $scanner, private readonly AuditLogger $audit) {}

    public static function maxBytes(): int
    {
        return (int) config('media.max_audio_kb') * 1024;
    }

    public static function maxLabel(): string
    {
        return round(config('media.max_audio_kb') / 1024).' MB';
    }

    /**
     * @param  string  $path  absolute path of the uploaded (or reassembled) file; it is copied, never moved
     */
    public function ingest(string $path, string $originalName, User $uploader): PodcastAudio
    {
        clearstatcache(true, $path);
        $size = (int) @filesize($path);
        if ($size <= 0) {
            throw self::fail('The audio file is empty. Choose the file again.');
        }
        if ($size > self::maxBytes()) {
            throw self::fail('The audio file is too large: the limit is '.self::maxLabel().'. Export it at a lower quality (for example MP3 at 128 kbps) and try again.');
        }

        $sniffed = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: '';
        $format = PodcastAudio::FORMATS[$sniffed] ?? null;
        if ($format === null) {
            throw self::fail('Only MP3 and M4A audio files are accepted, and this file is not one'.self::describe($sniffed).'. Export the episode as an MP3 file and upload that.');
        }

        $info = $this->analyse($path);
        $parsed = (string) ($info['fileformat'] ?? '');
        $duration = (float) ($info['playtime_seconds'] ?? 0);
        if (! in_array($parsed, self::PARSED_FORMATS[$format['mime']], true) || $duration < 1) {
            throw self::fail('The audio file could not be read. It may be damaged or only partly uploaded. Export it again as MP3 and upload it.');
        }
        if ((int) ($info['video']['resolution_x'] ?? 0) > 0) {
            throw self::fail('This file contains video. Upload the audio only, as an MP3 or M4A file.');
        }

        $sha = (string) hash_file('sha256', $path);
        // Reuse only a copy this person may attach (the same rule as the form's audio choices): their own upload,
        // or any upload for editors who may approve media. Anyone else gets their own copy, so another user's
        // row (name, uploader, id) is never handed out.
        $existing = PodcastAudio::query()->where('sha256', $sha)
            ->when(! $uploader->canAccess('media.approve'), fn ($q) => $q->where('uploaded_by', $uploader->id))
            ->oldest('id')->first();
        if ($existing !== null) {
            return $existing;
        }

        $scan = $this->scanner->scan($path);
        if ($scan['status'] === 'infected') {
            $this->audit->record('podcast_audio.rejected_malware', 'Upload by user #'.$uploader->id, ['detail' => $scan['detail']]);
            throw self::fail('The file was rejected by the malware scanner and was not saved.');
        }
        $scanAccepted = $scan['status'] === 'clean' || ($scan['status'] === 'unavailable' && config('media.allow_unscanned'));
        if (! $scanAccepted) {
            Log::warning('podcast_audio.scan_failed', ['status' => $scan['status'], 'detail' => $scan['detail'], 'size' => $size]);
            throw self::fail('The audio file could not be checked for malware right now, so it was not saved. Please try again in a few minutes.');
        }

        $uuid = (string) Str::uuid();
        $name = Str::limit(Str::slug(pathinfo($originalName, PATHINFO_FILENAME)), 80, '') ?: 'episode';
        $stored = Storage::disk('public')->putFileAs('podcast/'.$uuid, new File($path), $name.'.'.$format['extension'], 'public');
        if ($stored === false) {
            throw self::fail('The audio file could not be saved on the server. Please try again.');
        }

        $audio = PodcastAudio::create([
            'uuid' => $uuid,
            'path' => $stored,
            'original_name' => mb_substr(preg_replace('/[^\pL\pN._ ()-]+/u', '', $originalName) ?: 'audio', 0, 200),
            'mime' => $format['mime'],
            'size' => $size,
            'duration_seconds' => (int) round($duration),
            'sha256' => $sha,
            'scan_status' => $scan['status'],
            'scan_detail' => $scan['detail'] !== null ? mb_substr($scan['detail'], 0, 255) : null,
            'uploaded_by' => $uploader->id,
        ]);

        $this->audit->record('podcast_audio.uploaded', $audio, ['scan' => $scan['status'], 'size' => $size], $uploader);

        return $audio;
    }

    /** @return array<string, mixed> */
    private function analyse(string $path): array
    {
        try {
            $getId3 = new \getID3;
            $getId3->option_md5_data = false;
            $getId3->option_save_attachments = false;

            return $getId3->analyze($path);
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    private static function describe(string $mime): string
    {
        $kind = match (true) {
            str_starts_with($mime, 'image/') => 'an image',
            str_starts_with($mime, 'video/') => 'a video',
            str_starts_with($mime, 'text/') => 'a text file',
            in_array($mime, ['audio/x-wav', 'audio/wav', 'audio/vnd.wave'], true) => 'a WAV recording, which is too large for podcast apps',
            str_starts_with($mime, 'audio/') => 'an audio format podcast apps do not all support',
            default => null,
        };

        return $kind === null ? '' : ' (it looks like '.$kind.')';
    }

    private static function fail(string $message): ValidationException
    {
        return ValidationException::withMessages(['audio_file' => $message]);
    }
}
