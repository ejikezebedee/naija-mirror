<?php

namespace App\Jobs;

use App\Models\Video;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Media\Ffmpeg;
use App\Services\Media\MalwareScanner;
use App\Services\Media\VideoIngestor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * The slow part of a video upload, on the video worker: FFprobe checks, malware scan, conversion to web MP4 and
 * the poster frame. Runs on its own queue connection (config media.video_queue) whose retry_after exceeds this
 * job's timeout, and is tried once. A video that is not acceptable (not a video, too long, infected) is marked
 * failed with the reason and its file deleted; a conversion that fails or is interrupted keeps the original so an
 * editor can try again.
 */
class TranscodeVideo implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const MAX_DIMENSION = 8192;

    public int $tries = 1;

    public int $timeout;

    public function __construct(public readonly int $videoId)
    {
        // The conversion's own limit plus time for probing, scanning, the poster and copying.
        $this->timeout = (int) config('media.video_transcode_timeout') + 300;
        $this->afterCommit();
    }

    public function handle(Ffmpeg $ffmpeg, MalwareScanner $scanner, AuditLogger $audit, ContentCache $cache): void
    {
        // Claim the video so a duplicate job can never work on it twice.
        $claimed = DB::table('videos')->where('id', $this->videoId)->where('status', 'processing')->whereNull('processed_at')
            ->update(['processed_at' => now()]);
        $video = Video::query()->find($this->videoId);
        if ($claimed === 0 || $video === null || $video->source_path === null) {
            return;
        }

        $source = $video->source_path;
        $local = Storage::disk('local');
        $this->pruneWork();
        $original = $local->path($source);
        $format = VideoIngestor::formatOf($source);

        $probe = $ffmpeg->probe($original, $format);
        if ($probe === null || $probe['duration'] < 1 || $probe['width'] < 16 || $probe['height'] < 16) {
            $this->refuse($video, 'The video could not be read. It may be damaged or not really a video. Export it again as MP4 and upload it.');

            return;
        }
        if ($probe['width'] > self::MAX_DIMENSION || $probe['height'] > self::MAX_DIMENSION) {
            $this->refuse($video, 'The picture is larger than 8K. Export it at 1080p or 720p and upload it again.');

            return;
        }
        if ($probe['duration'] > (int) config('media.max_video_seconds')) {
            $this->refuse($video, 'The video is too long: the limit is '.intdiv((int) config('media.max_video_seconds'), 60).' minutes. Trim it and upload it again.');

            return;
        }
        $scan = $scanner->scan($original);
        if ($scan['status'] === 'infected') {
            $audit->record('video.rejected_malware', $video, ['detail' => $scan['detail']]);
            $this->refuse($video, 'The malware scanner rejected this file, so it was deleted.', 'infected');

            return;
        }
        if (! ($scan['status'] === 'clean' || ($scan['status'] === 'unavailable' && config('media.allow_unscanned')))) {
            Log::warning('video.scan_failed', ['video' => $video->id, 'status' => $scan['status'], 'detail' => $scan['detail']]);
            $this->refuse($video, 'The video could not be checked for malware, so it was deleted. Please upload it again in a few minutes.', $scan['status']);

            return;
        }
        $video->forceFill(['scan_status' => $scan['status'], 'duration_seconds' => (int) round($probe['duration']),
            'width' => $probe['width'], 'height' => $probe['height']])->save();

        $work = 'video-work/'.$video->uuid;
        $local->makeDirectory($work);
        $mp4 = $local->path($work.'/video.mp4');
        $jpg = $local->path($work.'/poster.jpg');
        try {
            $ffmpeg->transcode($original, $format, $mp4, (int) config('media.video_max_height'), (int) config('media.video_transcode_timeout'));
            $converted = $ffmpeg->probe($mp4, 'mov');
            if ($converted === null) {
                throw new \RuntimeException('converted file could not be read');
            }
            $ffmpeg->poster($mp4, $jpg, min(2.0, $converted['duration'] / 2));

            $directory = 'videos/'.$video->uuid;
            foreach (['video.mp4' => $mp4, 'poster.jpg' => $jpg] as $name => $file) {
                $in = fopen($file, 'rb');
                if ($in === false || ! Storage::disk('public')->writeStream($directory.'/'.$name, $in, ['visibility' => 'public'])) {
                    throw new \RuntimeException('could not store '.$name);
                }
                fclose($in);
            }
            $video->forceFill([
                'status' => 'ready', 'error' => null, 'path' => $directory.'/video.mp4', 'poster_path' => $directory.'/poster.jpg',
                'width' => $converted['width'], 'height' => $converted['height'], 'size' => (int) filesize($mp4),
                'duration_seconds' => (int) round($converted['duration']), 'source_path' => null,
            ])->save();
            $local->delete($source);
            $cache->bump();
        } catch (\Throwable $e) {
            Log::warning('video.transcode_failed', ['video' => $video->id, 'error' => mb_substr($e->getMessage(), 0, 1000)]);
            $this->conversionFailed($video);
        } finally {
            $local->deleteDirectory($work);
        }
    }

    /** The worker gave up (timeout, crash, deploy): keep the original so an editor can try again. */
    public function failed(?\Throwable $e): void
    {
        $video = Video::query()->find($this->videoId);
        if ($video !== null && $video->status === 'processing') {
            $this->conversionFailed($video);
        }
    }

    private function conversionFailed(Video $video): void
    {
        $video->forceFill(['status' => 'failed',
            'error' => 'The conversion did not finish. An editor can try again; if it fails again, export the video as MP4 (H.264) and upload it again.'])->save();
    }

    /** Not acceptable at all: delete the upload and say why. */
    private function refuse(Video $video, string $reason, ?string $scan = null): void
    {
        if ($video->source_path !== null) {
            Storage::disk('local')->delete($video->source_path);
        }
        $video->forceFill(['status' => 'failed', 'source_path' => null, 'error' => $reason] + ($scan !== null ? ['scan_status' => $scan] : []))->save();
    }

    /** Work directories left by a worker that was killed mid-conversion. */
    private function pruneWork(): void
    {
        $local = Storage::disk('local');
        foreach ($local->directories('video-work') as $directory) {
            if ($local->lastModified($directory) < now()->subDay()->getTimestamp()) {
                $local->deleteDirectory($directory);
            }
        }
    }
}
