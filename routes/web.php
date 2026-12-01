<?php

use App\Http\Controllers\Auth\InvitationController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Public\ArticleController;
use App\Http\Controllers\Public\AudienceController;
use App\Http\Controllers\Public\EnquiryController;
use App\Http\Controllers\Public\FeedController;
use App\Http\Controllers\Public\PageController;
use App\Http\Controllers\Public\PodcastController;
use App\Http\Controllers\Public\SectionController;
use Illuminate\Support\Facades\Route;

/*
| Public website
*/
Route::get('/', [SectionController::class, 'home'])->name('home');
Route::get('/politics', [SectionController::class, 'politics'])->name('politics');
require __DIR__.'/politics.php';
Route::get('/politics/{slug}', [SectionController::class, 'politicsTopic'])->name('politics.topic');
Route::get('/sections/{slug}', [SectionController::class, 'section'])->name('section');
Route::get('/podcast', [PodcastController::class, 'index'])->name('podcast');
Route::get('/podcast/feed.xml', [PodcastController::class, 'feed'])->name('podcast.feed');
Route::get('/topics/{tag:slug}', [SectionController::class, 'tag'])->name('tag');
Route::get('/authors/{user:slug}', [SectionController::class, 'author'])->name('author');
Route::get('/search', [SectionController::class, 'search'])->middleware('throttle:search')->name('search');
Route::get('/article/{slug}', [ArticleController::class, 'show'])->name('article');
Route::get('/preview/{article}', [ArticleController::class, 'sharedPreview'])->middleware('signed')->name('preview.shared');

Route::get('/about', [PageController::class, 'about'])->name('about');
Route::get('/editorial-policy', [PageController::class, 'policy'])->name('policy');
Route::get('/privacy', [PageController::class, 'privacy'])->name('privacy');
Route::get('/contact', [PageController::class, 'contact'])->name('contact');
Route::get('/corrections', [PageController::class, 'corrections'])->name('corrections');
Route::get('/cookies', [PageController::class, 'cookies'])->name('cookies');
Route::post('/contact', [EnquiryController::class, 'store'])->middleware('throttle:contact')->name('contact.send');
// Alternative addresses readers or other sites may use; the established URLs stay canonical.
Route::permanentRedirect('/rss.xml', '/feed.xml');
Route::permanentRedirect('/political-database', '/politics/data');
Route::permanentRedirect('/cookie-settings', '/cookies');

Route::get('/robots.txt', [FeedController::class, 'robots'])->name('robots');
Route::get('/ads.txt', [FeedController::class, 'adsTxt'])->name('ads.txt');
Route::get('/sitemap.xml', [FeedController::class, 'sitemapIndex'])->name('sitemap');
Route::get('/sitemaps/{name}.xml', [FeedController::class, 'sitemap'])->where('name', '[a-z0-9-]+')->name('sitemap.shard');
Route::get('/news-sitemap.xml', [FeedController::class, 'newsSitemap'])->name('sitemap.news');
Route::get('/feed.xml', [FeedController::class, 'feed'])->name('feed');

Route::middleware('throttle:public-forms')->group(function () {
    Route::post('/newsletter', [AudienceController::class, 'subscribe'])->name('newsletter.subscribe');
    Route::post('/article/{slug}/comments', [AudienceController::class, 'comment'])->name('comments.store');
});
Route::get('/newsletter/confirm/{token}', [AudienceController::class, 'confirm'])->where('token', '[A-Za-z0-9]{40,80}')->name('newsletter.confirm');
Route::get('/newsletter/unsubscribe/{subscriber}', [AudienceController::class, 'unsubscribeForm'])->middleware('signed')->name('newsletter.unsubscribe');
Route::post('/newsletter/unsubscribe/{subscriber}', [AudienceController::class, 'unsubscribe'])->middleware('signed')->name('newsletter.unsubscribe.confirm');

/*
| Staff authentication
*/
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'form'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:login');
    Route::get('/login/verify', [LoginController::class, 'challengeForm'])->name('login.mfa');
    Route::post('/login/verify', [LoginController::class, 'challenge'])->middleware('throttle:login');
    Route::get('/invitations/{token}', [InvitationController::class, 'show'])->where('token', '[A-Za-z0-9]{40,80}')->name('invitations.show');
    Route::post('/invitations/{token}', [InvitationController::class, 'accept'])->where('token', '[A-Za-z0-9]{40,80}')->middleware('throttle:login');
});
Route::post('/logout', [LoginController::class, 'logout'])->middleware('auth')->name('logout');

require __DIR__.'/admin.php';
