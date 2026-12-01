<?php

namespace App\Services\Media;

use Illuminate\Validation\ValidationException;

/**
 * Turns an uploaded WebVTT or SRT caption file into a clean WebVTT file. Nothing is passed through as uploaded:
 * the result is rebuilt from validated cue timings and the cue text, keeping only <b>, <i> and <u>; STYLE,
 * REGION and NOTE blocks are dropped.
 */
class CaptionConverter
{
    public const MAX_BYTES = 512 * 1024;

    private const TIME = '(?:(\d{1,2}):)?(\d{2}):(\d{2})[.,](\d{3})';

    public function toVtt(string $text): string
    {
        if ($text === '' || strlen($text) > self::MAX_BYTES) {
            $this->fail('The caption file must be between 1 byte and 512 KB.');
        }
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = (string) mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        // Control characters have no place in captions (and \x01/\x02 are used below as tag placeholders).
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text) ?? '';

        $cues = [];
        foreach (preg_split("/\n{2,}/", trim($text)) ?: [] as $block) {
            $lines = explode("\n", trim($block));
            // The timing line is the first or (after a cue number or identifier) the second line.
            $timingAt = null;
            foreach (array_slice($lines, 0, 2, true) as $i => $line) {
                if (str_contains($line, '-->')) {
                    $timingAt = $i;
                    break;
                }
            }
            if ($timingAt === null) {
                continue;
            }
            if (! preg_match('/^\s*'.self::TIME.'\s*-->\s*'.self::TIME.'(.*)$/', $lines[$timingAt], $m)) {
                $this->fail('A caption timing line could not be read: "'.mb_substr($lines[$timingAt], 0, 60).'". Times look like 00:01:02.500 --> 00:01:05.000.');
            }
            $start = $this->ms($m[1], $m[2], $m[3], $m[4]);
            $end = $this->ms($m[5], $m[6], $m[7], $m[8]);
            if ($end <= $start) {
                $this->fail('A caption ends before it starts ('.$this->stamp($start).').');
            }
            $settings = $this->settings($m[9]);
            $body = [];
            foreach (array_slice($lines, $timingAt + 1) as $line) {
                $clean = trim($this->cleanText($line));
                if ($clean !== '') {
                    $body[] = $clean;
                }
            }
            if ($body === []) {
                continue;
            }
            $cues[] = $this->stamp($start).' --> '.$this->stamp($end).($settings !== '' ? ' '.$settings : '')."\n".implode("\n", $body);
            if (count($cues) > 5000) {
                $this->fail('A caption file can have at most 5,000 captions.');
            }
        }
        if ($cues === []) {
            $this->fail('No captions were found. Upload a WebVTT (.vtt) or SubRip (.srt) file with timed captions.');
        }

        return "WEBVTT\n\n".implode("\n\n", $cues)."\n";
    }

    private function cleanText(string $line): string
    {
        // Keep <b>, <i>, <u> (open and close, no attributes); remove every other tag; escape stray brackets (so a
        // "-->" in the text can never end a cue).
        $line = preg_replace('#<(/?)(b|i|u)(?:\.[\w.-]*)?>#i', "\x01$1$2\x02", $line) ?? '';
        $line = preg_replace('#<[^>]*>#', '', $line) ?? '';
        $line = str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $line);
        $line = str_replace(["\x01", "\x02"], ['<', '>'], $line);

        return mb_substr($line, 0, 500);
    }

    /** Only the standard cue settings, with plain values. */
    private function settings(string $raw): string
    {
        $kept = [];
        foreach (preg_split('/\s+/', trim($raw)) ?: [] as $setting) {
            if (preg_match('/^(align|line|position|size|vertical):[A-Za-z0-9.%,-]{1,20}$/', $setting)) {
                $kept[] = $setting;
            }
        }

        return implode(' ', $kept);
    }

    private function ms(string $h, string $m, string $s, string $ms): int
    {
        if ((int) $m > 59 || (int) $s > 59) {
            $this->fail('A caption time has more than 59 minutes or seconds.');
        }

        return (((int) $h * 60 + (int) $m) * 60 + (int) $s) * 1000 + (int) $ms;
    }

    private function stamp(int $ms): string
    {
        return sprintf('%02d:%02d:%02d.%03d', intdiv($ms, 3600000), intdiv($ms % 3600000, 60000), intdiv($ms % 60000, 1000), $ms % 1000);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['captions' => $message]);
    }
}
