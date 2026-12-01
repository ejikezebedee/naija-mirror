<?php

namespace App\Services\Media;

use App\Models\Video;

/**
 * The HTML for a video in a story: the browser's own player (keyboard and screen-reader accessible), the poster
 * frame, caption tracks, a download link as fallback, and the caption and credit. Every value is escaped.
 */
class VideoRenderer
{
    public function render(Video $video): string
    {
        if (! $video->isReady()) {
            return '';
        }
        $tracks = '';
        foreach ($video->captions as $i => $caption) {
            $tracks .= '<track kind="captions" src="'.e(route('video.captions', [$video->uuid, $caption->language])).'" srclang="'.e($caption->language)
                .'" label="'.e($caption->label()).'"'.($i === 0 ? ' default' : '').'>';
        }
        $html = '<figure class="body-video"><video controls preload="metadata" playsinline'
            .' width="'.max(1, $video->width).'" height="'.max(1, $video->height).'"'
            .($video->posterUrl() ? ' poster="'.e((string) $video->posterUrl()).'"' : '')
            .' aria-label="'.e($video->title).'">'
            .'<source src="'.e((string) $video->url()).'" type="video/mp4">'.$tracks
            .'<a href="'.e((string) $video->url()).'">Download the video ('.e($video->durationLabel()).')</a></video>';
        $caption = trim((string) $video->caption);
        $credit = trim((string) $video->credit);
        $html .= '<figcaption>'.e($caption !== '' ? $caption : $video->title).($credit !== '' ? ' <span class="credit">'.e($credit).'</span>' : '')
            .' <span class="video-length">'.e($video->durationLabel()).'</span></figcaption>';

        return $html.'</figure>';
    }
}
