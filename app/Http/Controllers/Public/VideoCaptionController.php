<?php

namespace App\Http\Controllers\Public;

use App\Models\Video;
use App\Models\VideoCaption;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

/**
 * Caption tracks for the video player (same origin, so the <track> element can load them): for videos cleared for
 * stories, and for newsroom staff previewing a video before approval.
 */
class VideoCaptionController
{
    public function show(Request $request, string $uuid, string $language): Response
    {
        $video = Video::query()->with('captions')->where('uuid', $uuid)->where('status', 'ready')->firstOrFail();
        abort_unless($video->embeddable() || $request->user()?->canAccess('media.upload'), 404);
        $caption = VideoCaption::query()->where('video_id', $video->id)->where('language', $language)->firstOrFail();
        $disk = Storage::disk('local');
        abort_unless($disk->exists($caption->path), 404);

        return response((string) $disk->get($caption->path), 200, [
            'Content-Type' => 'text/vtt; charset=utf-8',
            'Cache-Control' => $video->embeddable() ? 'public, max-age=300' : 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
