<?php

namespace App\Services\Media;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Thin wrapper around the ffprobe and ffmpeg binaries. Arguments are always passed as a list (never through a
 * shell), paths are absolute files the application created, and every run has a time limit.
 *
 * Every input is opened with the container format fixed to the one detected from the file's content ("mov" for
 * MP4/MOV, "matroska" for WebM), only those demuxers allowed, and only local files: FFmpeg would otherwise guess
 * the format itself, and a crafted upload that sniffs as video but parses as a playlist or manifest (HLS, DASH,
 * concat) could make it open other files on the server.
 */
class Ffmpeg
{
    /** The two demuxers uploads may use; their names as FFmpeg's -format_whitelist expects them. */
    public const FORMATS = ['mov', 'matroska'];

    private const FORMAT_WHITELIST = 'mov,mp4,m4a,3gp,3g2,mj2,matroska,webm';

    /**
     * @param  'mov'|'matroska'  $format
     * @return array{duration: float, width: int, height: int, video_codec: string, has_audio: bool}|null null when the file is not a readable video
     */
    public function probe(string $path, string $format): ?array
    {
        $process = new Process([(string) config('media.ffprobe'), '-v', 'error', ...$this->input($format), '-print_format', 'json',
            '-show_format', '-show_streams', $path]);
        $process->setTimeout(60);
        $process->run();
        if (! $process->isSuccessful()) {
            return null;
        }
        $data = json_decode($process->getOutput(), true);
        if (! is_array($data)) {
            return null;
        }
        $video = null;
        $hasAudio = false;
        foreach ((array) ($data['streams'] ?? []) as $stream) {
            $type = $stream['codec_type'] ?? null;
            // Cover art in audio files is a "video" stream with attached_pic; it is not a video.
            if ($type === 'video' && $video === null && empty($stream['disposition']['attached_pic'])) {
                $video = $stream;
            } elseif ($type === 'audio') {
                $hasAudio = true;
            }
        }
        if ($video === null) {
            return null;
        }
        $duration = (float) ($data['format']['duration'] ?? $video['duration'] ?? 0);

        return ['duration' => $duration, 'width' => (int) ($video['width'] ?? 0), 'height' => (int) ($video['height'] ?? 0),
            'video_codec' => (string) ($video['codec_name'] ?? ''), 'has_audio' => $hasAudio];
    }

    /**
     * Web MP4: H.264 (yuv420p) at most $maxHeight lines, AAC stereo audio when present, the index at the start of the
     * file for quick playback, and all metadata removed (phone videos carry the recording location).
     *
     * @param  'mov'|'matroska'  $format
     */
    public function transcode(string $input, string $format, string $output, int $maxHeight, int $timeout): void
    {
        $this->run([
            (string) config('media.ffmpeg'), '-hide_banner', '-nostdin', '-y', ...$this->input($format), '-i', $input,
            // "V" (capital) skips cover-art pictures, so the real video stream is converted.
            '-map', '0:V:0', '-map', '0:a:0?',
            '-vf', 'scale=-2:min('.$maxHeight.'\,trunc(ih/2)*2)',
            '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '23', '-pix_fmt', 'yuv420p', '-profile:v', 'high',
            '-c:a', 'aac', '-b:a', '128k', '-ac', '2',
            '-map_metadata', '-1', '-map_chapters', '-1', '-movflags', '+faststart',
            '-f', 'mp4', $output,
        ], $timeout);
    }

    /** A JPEG still from $seconds into a video this class produced (MP4). */
    public function poster(string $input, string $output, float $seconds): void
    {
        $this->run([
            (string) config('media.ffmpeg'), '-hide_banner', '-nostdin', '-y', '-ss', number_format(max(0, $seconds), 2, '.', ''),
            ...$this->input('mov'), '-i', $input,
            '-frames:v', '1', '-q:v', '3', '-map_metadata', '-1', '-f', 'image2', $output,
        ], 120);
    }

    /** @return list<string> input options that pin the demuxer and allow only local files */
    private function input(string $format): array
    {
        if (! in_array($format, self::FORMATS, true)) {
            throw new RuntimeException('unsupported input format');
        }

        return ['-protocol_whitelist', 'file', '-format_whitelist', self::FORMAT_WHITELIST, '-f', $format];
    }

    /** @param list<string> $command */
    private function run(array $command, int $timeout): void
    {
        $process = new Process($command);
        $process->setTimeout($timeout);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException('ffmpeg failed (exit '.$process->getExitCode().'): '.mb_substr(trim($process->getErrorOutput()), -800));
        }
    }
}
