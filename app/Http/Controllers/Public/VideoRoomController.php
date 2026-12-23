<?php

namespace App\Http\Controllers\Public;

use App\Support\ListingPaginator;
use App\Support\Rooms;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The video room (/videos): every published story with a YouTube or TikTok video, with shelves for some topics. */
class VideoRoomController
{
    public function __invoke(Request $request): View
    {
        $videos = ListingPaginator::for($request, Rooms::videos(), (int) config('site.per_page'));
        $shelves = [];
        if ($videos->currentPage() === 1) {
            foreach (Rooms::SHELVES as $slug => $title) {
                $stories = Rooms::videos()->whereHas('tags', fn ($q) => $q->where('tags.slug', $slug))->limit(8)->get();
                if ($stories->isNotEmpty()) {
                    $shelves[] = ['slug' => $slug, 'title' => $title, 'stories' => $stories];
                }
            }
        }

        return view('videos', ['videos' => $videos, 'shelves' => $shelves]);
    }
}
