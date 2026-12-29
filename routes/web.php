<?php

use App\Http\Controllers\Auth\InvitationController;
use App\Http\Controllers\Auth\ConfirmPasswordController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Public\AccountabilityController;
use App\Http\Controllers\Public\AdClickController;
use App\Http\Controllers\Public\ArticleController;
use App\Http\Controllers\Public\DataController;
use App\Http\Controllers\Public\VideoCaptionController;
use App\Http\Controllers\Public\ComplaintController;
use App\Http\Controllers\Public\CoverageController;
use App\Http\Controllers\Public\AudienceController;
use App\Http\Controllers\Public\CommentController;
use App\Http\Controllers\Public\EnquiryController;
use App\Http\Controllers\Public\FeedController;
use App\Http\Controllers\Public\HitController;
use App\Http\Controllers\Public\PageController;
use App\Http\Controllers\Public\PodcastController;
use App\Http\Controllers\Public\SectionController;
use App\Http\Controllers\Public\ReaderController;
use Illuminate\Support\Facades\Route;

/*
| Public website
| Routes with 'page-cache' are kept ready-built on the server for readers who are not signed in
| ('page-cache:paged' on listings that take ?page=N through App\Support\ListingPaginator)
| (App\Http\Middleware\CacheAnonymousPages: never for staff, previews, admin, forms or search).
*/
Route::get('/', [SectionController::class, 'home'])->middleware('page-cache')->name('home');
Route::get('/edition/language', [\App\Http\Controllers\Public\LanguageController::class, 'detect'])
    ->middleware('throttle:120,1,edition-detect')->name('edition.language');
Route::post('/edition/text', [\App\Http\Controllers\Public\LanguageController::class, 'translate'])
    ->middleware('throttle:180,1,edition-text')->name('edition.text');
// Reader identity is separate from the staff and advertiser guards.
Route::get('/reader', [ReaderController::class, 'show'])->name('reader');
Route::post('/reader/code', [ReaderController::class, 'send'])->middleware('throttle:public-forms')->name('reader.send');
Route::post('/reader/verify', [ReaderController::class, 'verify'])->middleware('throttle:15,1')->name('reader.verify');
Route::post('/reader/logout', [ReaderController::class, 'logout'])->name('reader.logout');
Route::controller(\App\Http\Controllers\Public\CustomerController::class)->prefix('reader')->middleware('throttle:reader-account')->group(function () {
    Route::put('/name', 'rename')->name('reader.name');
    Route::post('/addresses', 'addAddress')->name('reader.addresses');
    Route::put('/addresses/{address}/default', 'useAddress')->whereNumber('address')->name('reader.address.default');
    Route::put('/addresses/{address}', 'changeAddress')->whereNumber('address')->name('reader.address.change');
    Route::delete('/devices/{device}', 'endDevice')->whereNumber('device')->name('reader.device.end');
    Route::delete('/addresses/{address}', 'forgetAddress')->whereNumber('address')->name('reader.address.delete');
    Route::post('/orders/{order:uuid}/again', 'again')->whereUuid('order')->name('reader.again');
    Route::post('/everywhere', 'everywhere')->name('reader.everywhere');
    Route::get('/data', 'data')->name('reader.data');
    Route::delete('/', 'destroy')->name('reader.delete');
});

Route::get('/politics', [SectionController::class, 'politics'])->middleware('page-cache')->name('politics');
require __DIR__.'/politics.php';
Route::get('/politics/{slug}', [SectionController::class, 'politicsTopic'])->middleware('page-cache')->name('politics.topic');
// Every section, grouped as in the header menu (config/navigation.php): where a menu group goes without JavaScript.
Route::get('/sections', [SectionController::class, 'index'])->middleware('page-cache')->name('sections');
Route::get('/sections/{slug}',[SectionController::class, 'section'])->middleware('page-cache:paged')->name('section');
Route::get('/sections/{slug}/feed.xml', [\App\Http\Controllers\Public\FeedController::class, 'sectionFeed'])->where('slug', '[a-z0-9-]{1,80}')->name('section.feed');
// Transfer Mirror: the section transfer-mirror has these pages of its own; /sections/transfer-mirror leads here (App\Support\TransferMirror).
Route::get('/football', [\App\Http\Controllers\Public\FootballController::class, 'index'])->middleware('page-cache')->name('football');
Route::get('/football/{format}', [\App\Http\Controllers\Public\FootballController::class, 'format'])
    ->whereIn('format', [...array_keys(\App\Support\TransferMirror::FORMATS), \App\Http\Controllers\Public\FootballController::ALL])->middleware('page-cache:paged')->name('football.format');
Route::get('/podcast', [PodcastController::class, 'index'])->middleware('page-cache:paged')->name('podcast');
// Global coverage: country pages and the Autonomist Movements hub (config/coverage.php, config/autonomist_movements.php)
Route::get('/countries/nigeria/states', [CoverageController::class, 'nigerianStates'])->middleware('page-cache')->name('nigeria.states');
Route::get('/countries/nigeria/{state}', [CoverageController::class, 'nigerianState'])->where('state', '[a-z-]+')->middleware('page-cache:paged')->name('nigeria.state');
Route::get('/countries/{slug}', [CoverageController::class, 'country'])->where('slug', '[a-z-]+')->middleware('page-cache:paged')->name('country');
Route::get('/autonomist-movements', [CoverageController::class, 'movements'])->middleware('page-cache:paged')->name('movements');
Route::get('/autonomist-movements/{slug}', [CoverageController::class, 'movementsCountry'])->where('slug', '[a-z-]+')->middleware('page-cache:paged')->name('movements.country');
// Durable coverage hubs (config/hubs.php, App\Support\Hubs): one persistent page per hub.
Route::get('/hubs/{slug}', [\App\Http\Controllers\Public\HubController::class, 'show'])->where('slug', '[a-z0-9-]{1,80}')->name('hub');
// Government Accountability Centre
Route::prefix('accountability')->name('accountability')->group(function () {
    Route::get('/', [AccountabilityController::class, 'hub']);
    Route::get('/projects', [AccountabilityController::class, 'projects'])->name('.projects');
    Route::get('/projects/{slug}', [AccountabilityController::class, 'project'])->name('.project');
    Route::get('/promises', [AccountabilityController::class, 'promises'])->name('.promises');
    Route::get('/promises/{slug}', [AccountabilityController::class, 'promise'])->name('.promise');
    Route::get('/budgets', [AccountabilityController::class, 'budgets'])->name('.budgets');
    Route::get('/evidence', [AccountabilityController::class, 'evidence'])->name('.evidence');
    Route::get('/report', [AccountabilityController::class, 'reportForm'])->name('.report');
    Route::post('/report', [AccountabilityController::class, 'storeReport'])->middleware('throttle:public-forms')->name('.report.store');
});
// The rooms beside the news (App\Support\Rooms): videos and the shop
Route::get('/videos', \App\Http\Controllers\Public\VideoRoomController::class)->middleware('page-cache:paged')->name('videos');
// People tell their own stories (App\Support\StoryRoom). The form comes before the people, and nobody can have its address.
Route::controller(\App\Http\Controllers\Public\StorytellersController::class)->group(function () {
    Route::get('/storytellers', 'index')->middleware('page-cache:paged')->name('storytellers');
    Route::get('/storytellers/'.\App\Support\StoryRoom::FORM_SLUG, 'tell')->name('storytellers.tell');
    Route::post('/storytellers/'.\App\Support\StoryRoom::FORM_SLUG, 'send')->middleware('throttle:20,60,story-form')->name('storytellers.send');
    Route::get('/storytellers/{person}', 'person')->where('person', '[a-z0-9-]{1,100}')->middleware('page-cache')->name('storytellers.person');
    Route::get('/storytellers/{person}/{story}', 'story')->where(['person' => '[a-z0-9-]{1,100}', 'story' => '[a-z0-9-]{1,100}'])->middleware('page-cache')->name('storytellers.story');
});
Route::get('/shop', [\App\Http\Controllers\Public\ShopController::class, 'index'])->middleware('page-cache')->name('shop');
Route::get('/partners', [\App\Http\Controllers\Public\ShopPartnerController::class, 'page'])->name('shop.partners');
Route::get('/shop/feed.xml', [\App\Http\Controllers\Public\ShopController::class, 'feed'])->name('shop.feed');
Route::get('/shop/recalls', [\App\Http\Controllers\Public\ShopController::class, 'recalls'])->middleware('page-cache')->name('shop.recalls');
Route::get('/shop/feed/{channel}/{token}', \App\Http\Controllers\Public\ShopChannelController::class)->where(['channel' => '[a-z]{1,20}', 'token' => '[A-Za-z0-9]{40,64}'])->middleware('throttle:60,1')->name('shop.channel');
// Buyers give something back, withdraw from an order, or ask something (App\Services\Shop\Returns, App\Services\Shop\Care)
Route::controller(\App\Http\Controllers\Public\ShopReturnController::class)->group(function () {
    Route::get('/shop/help', 'help')->name('shop.help');
    Route::get('/shop/withdraw', 'form')->name('shop.withdraw');
    Route::post('/shop/withdraw', 'check')->middleware('throttle:15,10,shop-withdraw')->name('shop.withdraw.check');
    Route::post('/shop/withdraw/confirm', 'confirm')->middleware('throttle:15,10,shop-withdraw')->name('shop.withdraw.confirm');
    Route::prefix('/shop/order/{order:uuid}')->whereUuid(['order', 'return', 'photo'])->group(function () {
        Route::get('/withdraw', 'withdrawal')->name('shop.order.withdraw');
        Route::post('/withdraw', 'withdraw')->middleware('throttle:15,10,shop-returns');
        Route::get('/return', 'create')->name('shop.return');
        Route::post('/return', 'store')->middleware('throttle:15,10,shop-returns');
        Route::get('/return/{return}', 'show')->name('shop.return.show');
        Route::post('/return/{return}/cancel', 'cancel')->middleware('throttle:15,1')->name('shop.return.cancel');
        Route::post('/return/{return}/withdraw', 'withdrawInstead')->middleware('throttle:15,1')->name('shop.return.withdraw');
        Route::post('/return/{return}/object', 'object')->middleware('throttle:15,1')->name('shop.return.object');
        Route::post('/return/{return}/track', 'track')->middleware('throttle:15,1')->name('shop.return.track');
        Route::get('/return/{return}/label', 'label')->name('shop.return.label');
        Route::get('/return/{return}/photo/{photo}', 'photo')->middleware('throttle:120,1')->name('shop.return.photo');
    });
});
Route::controller(\App\Http\Controllers\Public\ShopTicketController::class)->group(function () {
    Route::get('/shop/order/{order:uuid}/question', 'create')->whereUuid('order')->name('shop.order.question');
    Route::post('/shop/order/{order:uuid}/question', 'store')->whereUuid('order')->middleware('throttle:15,10,shop-tickets');
    Route::prefix('/shop/ticket/{ticket}')->whereUuid(['ticket', 'photo'])->group(function () {
        Route::get('/', 'show')->name('shop.ticket');
        Route::post('/', 'write')->middleware('throttle:15,10,shop-tickets');
        Route::post('/solved', 'solved')->middleware('throttle:15,1')->name('shop.ticket.solved');
        Route::get('/photo/{photo}', 'photo')->middleware('throttle:120,1')->name('shop.ticket.photo');
    });
});
Route::get('/shop/compare', [\App\Http\Controllers\Public\ShopController::class, 'compare'])->middleware('throttle:60,1')->name('shop.compare');
Route::get('/shop/seen', [\App\Http\Controllers\Public\ShopController::class, 'seen'])->middleware('throttle:120,1')->name('shop.seen');
Route::get('/shop/suggest', [\App\Http\Controllers\Public\ShopController::class, 'suggest'])->middleware('throttle:240,1')->name('shop.suggest');
Route::get('/shop/{slug}', [\App\Http\Controllers\Public\ShopController::class, 'show'])->where('slug', '[a-z0-9-]{1,180}')->middleware([\App\Http\Middleware\RememberProduct::class, 'page-cache'])->name('shop.product');
Route::get('/shop/{slug}/quick', [\App\Http\Controllers\Public\ShopController::class, 'quick'])->where('slug', '[a-z0-9-]{1,180}')->middleware('page-cache')->name('shop.quick');
// An email about a cart somebody left, only for customers who asked for it
Route::controller(\App\Http\Controllers\Public\BasketReminderController::class)->group(function () {
    Route::post('/reader/cart-reminder', 'agree')->middleware('throttle:reader-account')->name('reader.reminder');
    Route::delete('/reader/cart-reminder', 'stop')->middleware('throttle:reader-account')->name('reader.reminder.stop');
    Route::get('/shop/reminder/{uuid}', 'page')->whereUuid('uuid')->middleware('signed')->name('shop.reminder.stop');
    Route::post('/shop/reminder/{uuid}', 'off')->whereUuid('uuid')->middleware('signed')->name('shop.reminder.off')
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class]); // RFC 8058 one-click, like the newsletter; the signature authorises it
});
// One email when a sold-out size is back, for visitors who confirmed their address (App\Services\Shop\BackInStock)
Route::controller(\App\Http\Controllers\Public\BackInStockController::class)->prefix('/shop/back-in-stock')->name('shop.back.')->group(function () {
    Route::post('/', 'ask')->middleware('throttle:public-forms')->name('ask');
    Route::get('/yes/{token}', 'page')->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:60,1')->name('confirm');
    Route::post('/yes/{token}', 'confirm')->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:60,1');
    Route::get('/stop/{person}', 'stopPage')->where('person', '[a-f0-9]{64}')->middleware('signed')->name('stop');
    Route::post('/stop/{person}', 'stop')->where('person', '[a-f0-9]{64}')->middleware('signed')->name('off')
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class]); // RFC 8058 one-click, like the newsletter; the signature authorises it
});
// Files somebody bought: a link for another device, news of a version, and what everyone may see before (App\Services\Shop\Files)
Route::controller(\App\Http\Controllers\Public\ShopFileController::class)->group(function () {
    Route::get('/shop/file/{right:uuid}', 'file')->whereUuid('right')->middleware(['signed', 'throttle:60,1'])->name('shop.file');
    Route::get('/shop/preview/{slug}', 'preview')->where('slug', '[a-z0-9-]{1,180}')->middleware('throttle:120,1')->name('shop.preview');
    Route::post('/shop/order/{order:uuid}/files/{item:id}/link', 'link')->whereUuid('order')->whereNumber('item')->withoutScopedBindings()->middleware('throttle:15,1')->name('shop.order.file.link');
    Route::post('/shop/order/{order:uuid}/files/{item:id}/news', 'news')->whereUuid('order')->whereNumber('item')->withoutScopedBindings()->middleware('throttle:15,1')->name('shop.order.file.news');
});
// Companies that buy many pieces (App\Services\Shop\Wholesale)
Route::controller(\App\Http\Controllers\Public\ShopWholesaleController::class)->prefix('/wholesale')->middleware('throttle:60,1')->group(function () {
    Route::get('/', 'index')->name('shop.wholesale');
    Route::post('/', 'ask')->middleware('throttle:reader-account')->name('shop.wholesale.ask');
    Route::get('/order', 'start')->name('shop.wholesale.start');
    Route::post('/order', 'order')->name('shop.wholesale.order');
    Route::post('/quotes', 'quote')->name('shop.wholesale.quotes');
    Route::get('/quotes/{uuid}', 'offer')->whereUuid('uuid')->name('shop.wholesale.quote');
    Route::post('/quotes/{uuid}', 'accept')->whereUuid('uuid')->name('shop.wholesale.quote.accept');
    Route::get('/statement', 'statement')->name('shop.wholesale.statement');
    Route::post('/people', 'invite')->middleware('throttle:reader-account')->name('shop.wholesale.people');
    Route::put('/people/{person}', 'allow')->whereNumber('person')->name('shop.wholesale.person');
    Route::delete('/people/{person}', 'leave')->whereNumber('person')->name('shop.wholesale.person.leave');
});
// Links that bring buyers: customers who invite friends, and partners with a commission
Route::controller(\App\Http\Controllers\Public\ShopPartnerController::class)->middleware('throttle:reader-account')->group(function () {
    Route::get('/shop/with/{code}', 'visit')->where('code', '[A-Za-z0-9-]{1,20}')->name('shop.with');
    Route::post('/partners', 'join')->name('shop.partners.join');
    Route::post('/reader/invite', 'invite')->name('reader.invite');
});
// Wish lists, reviews by buyers, and what this browser looked at
Route::controller(\App\Http\Controllers\Public\ShopCareController::class)->middleware('throttle:reader-account')->group(function () {
    Route::post('/reader/wishes', 'wish')->name('reader.wishes');
    Route::delete('/reader/wishes/{product}', 'unwish')->whereNumber('product')->name('reader.wish.delete');
    Route::post('/shop/{slug}/review', 'review')->where('slug', '[a-z0-9-]{1,180}')->name('shop.review');
    Route::delete('/shop/{slug}/review', 'unreview')->where('slug', '[a-z0-9-]{1,180}')->name('shop.unreview');
    Route::post('/shop/looked/forget', 'forgetLooked')->name('shop.looked.forget');
});
Route::get('/shop/page/{slug}', [\App\Http\Controllers\Public\ShopController::class, 'content'])->where('slug', '[a-z0-9-]{1,140}')->middleware('page-cache')->name('shop.page');
Route::get('/shop/collection/{slug}', [\App\Http\Controllers\Public\ShopController::class, 'collection'])->where('slug', '[a-z0-9-]{1,180}')->middleware('page-cache')->name('shop.collection');
Route::get('/shop/listen/{slug}', [\App\Http\Controllers\Public\ShopController::class, 'listen'])->where('slug', '[a-z0-9-]{1,180}')->middleware('throttle:120,1')->name('shop.listen');
// A customer's own design of a T-shirt (App\Services\Studio)
Route::controller(\App\Http\Controllers\Public\StudioController::class)->middleware(\App\Http\Middleware\KeepCart::class)->group(function () {
    Route::get('/shop/{slug}/design', 'show')->where('slug', '[a-z0-9-]{1,180}')->name('shop.design');
    Route::prefix('studio')->name('studio.')->group(function () {
        Route::post('/files', 'upload')->middleware('throttle:20,1')->name('files.store');
        Route::get('/files/{file}', 'file')->whereUuid('file')->middleware('throttle:240,1')->name('files.show');
        Route::delete('/files/{file}', 'deleteFile')->whereUuid('file')->middleware('throttle:60,1')->name('files.destroy');
        Route::get('/designs', 'index')->middleware('throttle:60,1')->name('designs');
        Route::post('/designs', 'store')->middleware('throttle:20,1')->name('designs.store');
        Route::get('/designs/{design}', 'open')->whereUuid('design')->middleware('throttle:120,1')->name('designs.show');
        Route::put('/designs/{design}', 'update')->whereUuid('design')->middleware('throttle:120,1')->name('designs.update');
        Route::delete('/designs/{design}', 'destroy')->whereUuid('design')->middleware('throttle:60,1')->name('designs.destroy');
        Route::get('/designs/{design}/versions/{revision}', 'version')->whereUuid('design')->whereNumber('revision')->middleware('throttle:60,1')->name('designs.version');
        Route::get('/designs/{design}/picture/{side}', 'picture')->whereUuid('design')->where('side', '[a-z_]{1,20}')->middleware('throttle:60,1')->name('designs.picture');
        Route::get('/approved/{artwork}/{side}', 'approved')->whereUuid('artwork')->where('side', '[a-z_]{1,20}')->middleware('throttle:120,1')->name('approved');
        Route::post('/designs/{design}/approve', 'approve')->whereUuid('design')->middleware('throttle:15,1')->name('designs.approve');
    });
});
Route::controller(\App\Http\Controllers\Public\CartController::class)->middleware(\App\Http\Middleware\KeepCart::class)->group(function () {
    Route::get('/cart', 'show')->name('shop.cart');
    Route::get('/cart/drawer', 'drawer')->name('shop.cart.drawer');
    Route::post('/cart', 'add')->middleware('throttle:60,1')->name('shop.cart.add');
    Route::put('/cart', 'update')->middleware('throttle:60,1')->name('shop.cart.update');
    Route::post('/cart/saved', 'saved')->middleware('throttle:60,1')->name('shop.cart.saved');
    Route::post('/cart/checkout', 'checkout')->middleware('throttle:buying')->name('shop.checkout');
    Route::get('/shop/order/{order:uuid}', 'order')->whereUuid('order')->name('shop.order');
    Route::get('/shop/pay/{order:uuid}', 'pay')->whereUuid('order')->middleware('throttle:buying')->name('shop.pay');
    Route::get('/shop/paid/{order:uuid}', 'paid')->whereUuid('order')->middleware('throttle:buying')->name('shop.paid');
    Route::get('/shop/order/{order:uuid}/design/{item:id}/{side}', 'design')->whereUuid('order')->whereNumber('item')->where('side', '[a-z_]{1,20}')->withoutScopedBindings()->middleware('throttle:120,1')->name('shop.order.design');
    Route::get('/shop/order/{order:uuid}/paper/{document:uuid}', 'paper')->whereUuid(['order', 'document'])->withoutScopedBindings()->middleware('throttle:60,1')->name('shop.order.paper');
    Route::get('/shop/order/{order:uuid}/paper/{document:uuid}/pdf', 'paperPdf')->whereUuid(['order', 'document'])->withoutScopedBindings()->middleware('throttle:30,1')->name('shop.order.paper.pdf');
    Route::get('/shop/download/{order:uuid}/{item:id}', 'download')->whereUuid('order')->whereNumber('item')->withoutScopedBindings()->middleware('throttle:60,1')->name('shop.download');
    // The pretend checkout: answers only where practice payments may run (local and testing).
    Route::get('/shop/practice/{order:uuid}', 'practice')->whereUuid('order')->middleware('signed')->name('shop.practice');
    Route::post('/shop/practice/{order:uuid}', 'practicePay')->whereUuid('order')->middleware('signed');
});
// Caption tracks for the story video player
Route::controller(\App\Http\Controllers\Public\MembershipController::class)->prefix('membership')->group(function () {
    Route::get('/', 'show')->name('membership');
    Route::get('/gift', 'gift')->name('membership.gift');
    Route::middleware('throttle:public-forms')->group(function () {
        Route::post('/join', 'join')->name('membership.join');
        Route::post('/gift', 'give')->name('membership.gift.give');
        Route::post('/gift/start/{token}', 'startGift')->where('token', '[A-Za-z0-9]{48}')->name('membership.gift.start');
        Route::post('/stop', 'stop')->name('membership.stop');
    });
    Route::get('/gift/start/{token}', 'openGift')->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:60,1')->name('membership.gift.open');
    Route::get('/order/{order:uuid}', 'order')->whereUuid('order')->name('membership.order');
    Route::get('/pay/{order:uuid}', 'pay')->whereUuid('order')->middleware('throttle:buying')->name('membership.pay');
    Route::get('/paid/{order:uuid}', 'paid')->whereUuid('order')->middleware('throttle:buying')->name('membership.paid');
    // The pretend checkout: answers only where practice payments may run (local and testing).
    Route::get('/practice/{order:uuid}', 'practice')->whereUuid('order')->middleware('signed')->name('membership.practice');
    Route::post('/practice/{order:uuid}', 'practicePay')->whereUuid('order')->middleware('signed');
});
Route::post('/notices/paystack', \App\Http\Controllers\Public\PaystackNoticeController::class)->middleware('throttle:600,1')->name('membership.notice')->withoutMiddleware([
    \Illuminate\Cookie\Middleware\EncryptCookies::class,
    \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
    \App\Http\Middleware\EnsureSessionIsCurrent::class,
]);
Route::get('/videos/{uuid}/captions/{language}.vtt', [VideoCaptionController::class, 'show'])
    ->where(['uuid' => '[0-9a-f-]{36}', 'language' => '[a-z]{2,3}'])->name('video.captions');
// Data journalism: published datasets
Route::get('/data', [DataController::class, 'index'])->name('data');
Route::get('/data/{slug}', [DataController::class, 'show'])->where('slug', '[a-z0-9-]+')->name('data.show');
Route::get('/data/{slug}/download.csv', [DataController::class, 'csv'])->where('slug', '[a-z0-9-]+')->middleware('throttle:60,1')->name('data.csv');
Route::get('/podcast/feed.xml', [PodcastController::class, 'feed'])->name('podcast.feed');
Route::get('/topics/{tag:slug}', [SectionController::class, 'tag'])->middleware('page-cache:paged')->name('tag');
Route::get('/authors/{user:slug}', [SectionController::class, 'author'])->middleware('page-cache:paged')->name('author');
// Every section together, newest first: what came in since the reader's last visit.
Route::get('/latest', [SectionController::class, 'latest'])->middleware('page-cache:paged')->name('latest');
Route::get('/search', [SectionController::class, 'search'])->middleware('throttle:search')->name('search');
Route::get('/news/{slug}', [ArticleController::class, 'show'])->middleware('page-cache')->name('article');
// The section card in the image slot of a story without a photo (Article::imageUrl): text only, not a photograph.
Route::get('/cards/{section}.svg', \App\Http\Controllers\Public\BrandCardController::class)->where('section', '[a-z0-9-]{1,60}')->name('brand-card');
// The link-preview picture of a story without a photo (App\Support\ShareCard): one per published story, at an address that
// changes with the headline. No session or cookies, so the picture can be cached. Rate limited per reader address.
Route::get('/share-cards/{code}-{version}.jpg', \App\Http\Controllers\Public\ShareCardController::class)
    ->where(['code' => \App\Support\ShortLink::PATTERN, 'version' => '[0-9a-f]{12}'])
    ->middleware('throttle:120,1,share-card')->name('share-card')->withoutMiddleware([
        \Illuminate\Cookie\Middleware\EncryptCookies::class,
        \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
        \App\Http\Middleware\EnsureSessionIsCurrent::class,
    ]);
// The same for a personal story of the Storytellers room (App\Support\StoryRoom).
Route::get('/share-cards/storytellers/{story}-{version}.jpg', [\App\Http\Controllers\Public\StorytellersController::class, 'card'])
    ->where(['story' => '[1-9][0-9]{0,17}', 'version' => '[0-9a-f]{12}'])
    ->middleware('throttle:120,1,share-card')->name('storytellers.card')->withoutMiddleware([
        \Illuminate\Cookie\Middleware\EncryptCookies::class,
        \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
        \App\Http\Middleware\EnsureSessionIsCurrent::class,
    ]);
// Addresses used before 2026-12-05: forwarded permanently to the story's current /news/ address.
Route::get('/article/{slug}', [ArticleController::class, 'legacy'])->name('article.legacy');
// Short share links (/s/<base-36 story number>): forwarded permanently to the story's /news/ address, which stays
// canonical. No session or cookies, so the forward can be cached. Rate limited per reader address.
Route::get('/s/{code}', \App\Http\Controllers\Public\ShortLinkController::class)->where('code', \App\Support\ShortLink::PATTERN)
    ->middleware('throttle:short-links')->name('short')->withoutMiddleware([
        \Illuminate\Cookie\Middleware\EncryptCookies::class,
        \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
        \App\Http\Middleware\EnsureSessionIsCurrent::class,
    ]);
// Reader analytics beacon (see App\Services\Analytics\Tracker). No session, cookies or CSRF token:
// it is sent by this site's own pages, checked by origin, and stores no personal data.
Route::post('/hit', HitController::class)->middleware('throttle:analytics')->name('analytics.hit')->withoutMiddleware([
    \Illuminate\Cookie\Middleware\EncryptCookies::class,
    \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
    \App\Http\Middleware\EnsureSessionIsCurrent::class,
]);
// Advert clicks: counted, then forwarded to the advertiser's stored address (signed; no session or cookies).
Route::get('/ad/{creative}/{slot}/{token}', AdClickController::class)->whereNumber('creative')
    ->where(['slot' => '[a-z-]{3,40}', 'token' => '[a-f0-9]{32}'])->middleware('throttle:analytics')->name('ad.click')->withoutMiddleware([
        \Illuminate\Cookie\Middleware\EncryptCookies::class,
        \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
        \App\Http\Middleware\EnsureSessionIsCurrent::class,
    ]);
Route::get('/preview/{article}', [ArticleController::class, 'sharedPreview'])->middleware('signed')->name('preview.shared');

Route::get('/about', [PageController::class, 'about'])->middleware('page-cache')->name('about');
Route::get('/editorial-policy', [PageController::class, 'policy'])->middleware('page-cache')->name('policy');
Route::get('/privacy', [PageController::class, 'privacy'])->middleware('page-cache')->name('privacy');
Route::get('/contact', [PageController::class, 'contact'])->name('contact');
Route::get('/corrections', [PageController::class, 'corrections'])->middleware('page-cache')->name('corrections');
Route::get('/cookies', [PageController::class, 'cookies'])->name('cookies');
Route::view('/developers', 'pages.developers')->name('developers');
Route::post('/contact', [EnquiryController::class, 'store'])->middleware('throttle:contact')->name('contact.send');
// Formal complaints about published content, and the complainant's appeal (signed, expiring link from the decision email).
Route::get('/complaints', [ComplaintController::class, 'form'])->name('complaints');
Route::post('/complaints', [ComplaintController::class, 'store'])->middleware('throttle:contact')->name('complaints.store');
Route::get('/complaints/{complaint}/appeal', [ComplaintController::class, 'appealForm'])->where('complaint', 'NC-[A-Z0-9]{6}')->middleware('signed')->name('complaints.appeal');
Route::post('/complaints/{complaint}/appeal', [ComplaintController::class, 'appeal'])->where('complaint', 'NC-[A-Z0-9]{6}')->middleware(['signed', 'throttle:contact'])->name('complaints.appeal.store');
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
Route::get('/feed-index.xml', [FeedController::class, 'feedForSearch'])->name('feed.search');

Route::middleware('throttle:public-forms')->group(function () {
    Route::post('/newsletter', [AudienceController::class, 'subscribe'])->name('newsletter.subscribe');
});
// Reader comments: a generous backstop per IPv6 /64 here (many readers can share one address); the real limits,
// per email address and per network, are in CommentGuard.
Route::middleware('throttle:comments')->group(function () {
    Route::post('/news/{slug}/comments', [CommentController::class, 'store'])->name('comments.store');
    Route::post('/article/{slug}/comments', [CommentController::class, 'store']);
    Route::post('/comments/{comment}/report', [CommentController::class, 'report'])->whereNumber('comment')->name('comments.report');
});
Route::get('/newsletter/confirm/{token}', [AudienceController::class, 'confirm'])->where('token', '[A-Za-z0-9]{40,80}')->name('newsletter.confirm');
Route::get('/newsletter/unsubscribe/{subscriber}', [AudienceController::class, 'unsubscribeForm'])->middleware('signed')->name('newsletter.unsubscribe');
Route::post('/newsletter/unsubscribe/{subscriber}', [AudienceController::class, 'unsubscribe'])->middleware('signed')->name('newsletter.unsubscribe.confirm')
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class]); // RFC 8058 one-click: mail clients send no CSRF token; the signature authorises it

/*
| Staff authentication
*/
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'form'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:login');
    Route::get('/login/verify', [LoginController::class, 'challengeForm'])->name('login.mfa');
    Route::post('/login/verify', [LoginController::class, 'challenge'])->middleware('throttle:login');
    Route::post('/login/passkey/options', [LoginController::class, 'passkeyOptions'])->middleware('throttle:login')->name('login.passkey.options');
    Route::post('/login/passkey', [LoginController::class, 'passkeyLogin'])->middleware('throttle:login')->name('login.passkey');
    Route::post('/login/verify/passkey/options', [LoginController::class, 'mfaPasskeyOptions'])->middleware('throttle:login')->name('login.mfa.passkey.options');
    Route::post('/login/verify/passkey', [LoginController::class, 'mfaPasskey'])->middleware('throttle:login')->name('login.mfa.passkey');
    Route::get('/invitations/{token}', [InvitationController::class, 'show'])->where('token', '[A-Za-z0-9]{40,80}')->name('invitations.show');
    Route::post('/invitations/{token}', [InvitationController::class, 'accept'])->where('token', '[A-Za-z0-9]{40,80}')->middleware('throttle:login');
});
Route::post('/logout', [LoginController::class, 'logout'])->middleware('auth')->name('logout');
// "Confirm your password" before a change to how someone signs in (SEC-M1). Not behind the 'mfa' or 'advertiser'
// middleware: staff and advertiser accounts both use it. The password check itself is limited per account
// (PasswordReauth); the throttle here only stops floods.
Route::middleware('auth')->group(function () {
    Route::get('/confirm-password', [ConfirmPasswordController::class, 'show'])->name('password.confirm');
    Route::post('/confirm-password', [ConfirmPasswordController::class, 'store'])->middleware('throttle:20,1');
});

require __DIR__.'/admin.php';
require __DIR__.'/advertiser.php';
