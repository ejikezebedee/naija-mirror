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

/*
| Automated newsroom API v1 (docs/newsroom/ARCHITECTURE.md §5). Scoped bearer tokens made on the server with
| `php artisan newsroom:token`; each request acts as the newsroom system account. Every POST needs an Idempotency-Key.
*/
// Rate limits are per token (60/min) and, for failed sign-ins, per address (AuthenticateNewsroomToken).
Route::prefix('newsroom/v1')->name('api.newsroom.')->group(function () {
    $auth = \App\Http\Middleware\AuthenticateNewsroomToken::class;
    $idempotent = \App\Http\Middleware\NewsroomIdempotency::class;
    $api = \App\Http\Controllers\Api\Newsroom\NewsroomController::class;

    Route::get('/status', [$api, 'status'])->middleware($auth)->name('status');
    Route::get('/stories', [$api, 'stories'])->middleware($auth.':stories:read')->name('stories');
    Route::get('/stories/uncovered', [$api, 'uncovered'])->middleware($auth.':stories:read')->name('stories.uncovered');
    Route::post('/media', [$api, 'media'])->middleware([$auth.':media:submit', $idempotent])->name('media');
    // The site's own cover, drawn by the server from the headline when there is no free photo; no picture is taken in.
    Route::post('/media/cover', [$api, 'drawCover'])->middleware([$auth.':media:submit', $idempotent])->name('media.cover');
    // A cover our own news engine drew from the facts of a football story; only its own key may hand it in.
    Route::post('/media/graphic', [$api, 'graphic'])->middleware([$auth.':media:submit', $idempotent])->name('media.graphic');
    Route::post('/packages', [$api, 'submit'])->middleware([$auth.':stories:submit', $idempotent])->name('packages');
    // A dry run: the Idempotency-Key is required but never stored, so every check runs the gates again.
    Route::post('/packages/check', [$api, 'check'])->middleware([$auth.':stories:submit', $idempotent.':dry-run'])->name('packages.check');
    Route::post('/packages/{id}/withdraw', [$api, 'withdraw'])->whereNumber('id')->middleware([$auth.':stories:submit', $idempotent])->name('withdraw');
    Route::post('/packages/{id}/verification', [$api, 'verify'])->whereNumber('id')->middleware([$auth.':stories:verify', $idempotent])->name('verification');
    Route::post('/packages/{id}/publish', [$api, 'publish'])->whereNumber('id')->middleware([$auth.':stories:publish', $idempotent])->name('publish');
    Route::post('/stories/{id}/corrections', [$api, 'correct'])->whereNumber('id')->middleware([$auth.':stories:correct', $idempotent])->name('corrections');
    Route::post('/stories/{id}/unpublish', [$api, 'unpublish'])->whereNumber('id')->middleware([$auth.':stories:unpublish', $idempotent])->name('unpublish');
    // A cover photo for a live AI story that has none (owner, 2026-12-12); never replaces an image. Three tokens, as for
    // a package: research proposes, verify checks (bound to the proposal's content hash), publish attaches.
    Route::post('/stories/{id}/cover-proposals', [$api, 'proposeCover'])->whereNumber('id')->middleware([$auth.':media:submit', $idempotent])->name('cover-proposals');
    Route::post('/cover-proposals/{id}/verification', [$api, 'verifyCover'])->whereNumber('id')->middleware([$auth.':stories:verify', $idempotent])->name('cover-verification');
    Route::post('/stories/{id}/cover', [$api, 'cover'])->whereNumber('id')->middleware([$auth.':stories:cover', $idempotent])->name('cover');
    Route::post('/stories/{id}/restore', [$api, 'restore'])->whereNumber('id')->middleware([$auth.':stories:correct', $idempotent])->name('restore');
});
