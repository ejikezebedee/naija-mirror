<?php

use App\Http\Controllers\Api\V1\PublicApiController as Api;
use Illuminate\Support\Facades\Route;

/*
| Public, read-only API v1 (prefix /api, 'api' middleware: no session or cookies, rate-limited per address).
| Published material only. Documentation: /api/v1/openapi.json and /developers.
*/
Route::prefix('v1')->name('api.v1.')->middleware('throttle:api')->group(function () {
    Route::get('/openapi.json', [Api::class, 'openapi'])->name('openapi');
    Route::get('/articles', [Api::class, 'articles'])->name('articles');
    Route::get('/articles/{slug}', [Api::class, 'show'])->where('slug', '[a-z0-9-]+')->name('article');
    Route::get('/categories', [Api::class, 'categories'])->name('categories');
    Route::get('/topics', [Api::class, 'topics'])->name('topics');
    Route::get('/authors', [Api::class, 'authors'])->name('authors');
    Route::get('/podcasts/episodes', [Api::class, 'podcastEpisodes'])->name('podcast.episodes');
    Route::get('/breaking-news', [Api::class, 'breaking'])->name('breaking');
    Route::get('/elections', [Api::class, 'elections'])->name('elections');
    Route::get('/public-projects', [Api::class, 'publicProjects'])->name('projects');
    Route::get('/promises', [Api::class, 'promises'])->name('promises');
    Route::get('/budgets', [Api::class, 'budgets'])->name('budgets');
});
