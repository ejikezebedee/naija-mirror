<?php

use App\Http\Controllers\Admin;
use App\Http\Controllers\Auth\ConfirmPasswordController;
use Illuminate\Support\Facades\Route;

/*
| Newsroom administration. Every route requires an authenticated, active staff
| account; MFA enrolment is enforced by the 'mfa' middleware; fine-grained
| permissions are checked in each controller through Gate abilities and policies.
*/
Route::prefix('admin')->name('admin.')->middleware(['auth', 'editorial', 'mfa'])->group(function () {
    Route::get('/', [Admin\DashboardController::class, 'index'])->name('dashboard');
    Route::get('/executive', [Admin\ExecutiveController::class, 'index'])->name('executive');
    Route::get('/notifications', [Admin\NotificationController::class, 'index'])->name('notifications');
    Route::get('/notifications/{id}', [Admin\NotificationController::class, 'open'])->whereUuid('id')->name('notifications.open');
    Route::post('/notifications/read', [Admin\NotificationController::class, 'readAll'])->name('notifications.read');

    // Own account and MFA
    Route::get('/account', [Admin\AccountController::class, 'edit'])->name('account');
    Route::put('/account', [Admin\AccountController::class, 'update'])->name('account.update');
    Route::post('/account/password', [Admin\AccountController::class, 'password'])->middleware('throttle:10,1')->name('account.password');
    Route::post('/account/sign-out-everywhere', [Admin\AccountController::class, 'revokeSessions'])->name('account.revoke');
    Route::post('/account/passkeys/options', [Admin\PasskeyController::class, 'options'])->middleware('throttle:20,1')->name('passkeys.options');
    Route::post('/account/passkeys', [Admin\PasskeyController::class, 'store'])->middleware('throttle:20,1')->name('passkeys.store');
    Route::delete('/account/passkeys/{passkey}', [Admin\PasskeyController::class, 'destroy'])->name('passkeys.destroy');
    // Replacing an authenticator, renewing recovery codes or resetting someone's two-step sign-in needs the password
    // typed again within 15 minutes (SEC-M1). First enrolment is not asked (RequirePasswordToReplaceMfa).
    Route::get('/account/mfa', [Admin\MfaController::class, 'setup'])->middleware(ConfirmPasswordController::REPLACE_MIDDLEWARE)->name('mfa.setup');
    Route::post('/account/mfa', [Admin\MfaController::class, 'confirm'])->middleware(ConfirmPasswordController::REPLACE_MIDDLEWARE)->name('mfa.confirm');
    Route::post('/account/mfa/recovery-codes', [Admin\MfaController::class, 'regenerate'])->middleware(ConfirmPasswordController::MIDDLEWARE)->name('mfa.recovery');

    // Articles and workflow
    Route::get('/articles', [Admin\ArticleController::class, 'index'])->name('articles');
    Route::post('/articles/bulk', [Admin\ArticleController::class, 'bulk'])->name('articles.bulk');
    Route::get('/articles/create', [Admin\ArticleController::class, 'create'])->name('create');
    Route::post('/articles', [Admin\ArticleController::class, 'store'])->name('store');
    Route::get('/articles/{article}/edit', [Admin\ArticleController::class, 'edit'])->name('edit');
    Route::put('/articles/{article}', [Admin\ArticleController::class, 'update'])->name('update');
    Route::get('/articles/{article}/preview', [Admin\ArticleController::class, 'preview'])->name('preview');
    Route::post('/articles/{article}/share', [Admin\ArticleController::class, 'share'])->name('share');
    Route::post('/articles/{article}/remove', [Admin\ArticleController::class, 'remove'])->name('articles.remove');
    Route::post('/articles/{article}/bring-back', [Admin\ArticleController::class, 'bringBack'])->name('articles.bring-back');
    Route::post('/articles/{article}/review', [Admin\ArticleController::class, 'review'])->name('review');
    Route::get('/articles/{article}/revisions', [Admin\ArticleController::class, 'revisions'])->name('revisions');
    // Podcast audio arrives in small parts (see PodcastAudioController); 300 MB is 75 parts of 4 MB.
    Route::post('/podcast-audio', [Admin\PodcastAudioController::class, 'chunk'])->middleware('throttle:300,1')->name('podcast-audio.chunk');
    Route::post('/articles/{article}/revisions/{revision}/restore', [Admin\ArticleController::class, 'restore'])->name('revisions.restore');
    Route::post('/render-preview', [Admin\ArticleController::class, 'renderPreview'])->name('render-preview');
    // "Post a video": a story from a YouTube or TikTok link (VideoLinkController; the uploaded-video studio is /videos).
    Route::get('/post-video', [Admin\VideoLinkController::class, 'create'])->name('post-video');
    Route::post('/post-video', [Admin\VideoLinkController::class, 'store'])->middleware('throttle:30,1')->name('post-video.store');
    Route::post('/post-video/lookup', [Admin\VideoLinkController::class, 'lookup'])->middleware('throttle:30,1')->name('post-video.lookup');

    Route::post('/articles/{article}/corrections', [Admin\ArticleExtrasController::class, 'storeCorrection'])->name('corrections.store');
    Route::post('/articles/{article}/sources', [Admin\ArticleExtrasController::class, 'storeSource'])->name('sources.store');
    Route::post('/sources/{source}/verify', [Admin\ArticleExtrasController::class, 'verifySource'])->name('sources.verify');
    Route::patch('/sources/{source}/movement-site', [Admin\ArticleExtrasController::class, 'markSourceMovementSite'])->name('sources.movement-site');
    Route::delete('/sources/{source}', [Admin\ArticleExtrasController::class, 'destroySource'])->name('sources.destroy');
    Route::put('/articles/{article}/fact-check', [Admin\ArticleExtrasController::class, 'saveFactCheck'])->name('factcheck.save');
    Route::post('/articles/{article}/fact-check/sign-off', [Admin\ArticleExtrasController::class, 'signOffFactCheck'])->name('factcheck.signoff');
    Route::post('/articles/{article}/live', [Admin\ArticleExtrasController::class, 'storeLiveUpdate'])->name('live.store');
    Route::post('/articles/{article}/live/end', [Admin\ArticleExtrasController::class, 'endLive'])->name('live.end');

    Route::get('/calendar', [Admin\CalendarController::class, 'index'])->name('calendar');

    // Newsroom: desks and assignments
    Route::get('/assignments', [Admin\NewsroomController::class, 'assignments'])->name('assignments');
    Route::post('/assignments', [Admin\NewsroomController::class, 'storeAssignment'])->name('assignments.store');
    Route::put('/assignments/{assignment}', [Admin\NewsroomController::class, 'updateAssignment'])->name('assignments.update');
    Route::post('/assignments/{assignment}/status', [Admin\NewsroomController::class, 'status'])->name('assignments.status');
    Route::get('/desks', [Admin\NewsroomController::class, 'desks'])->name('desks');
    Route::post('/desks', [Admin\NewsroomController::class, 'storeDesk'])->name('desks.store');
    Route::put('/desks/{desk}', [Admin\NewsroomController::class, 'updateDesk'])->name('desks.update');
    Route::delete('/desks/{desk}', [Admin\NewsroomController::class, 'destroyDesk'])->name('desks.destroy');

    // Accountability: readers' community reports (the trackers live in the political database screens)
    Route::get('/community-reports', [Admin\CommunityReportController::class, 'index'])->name('community-reports');
    Route::get('/community-reports/{report}', [Admin\CommunityReportController::class, 'show'])->name('community-reports.show');
    Route::put('/community-reports/{report}', [Admin\CommunityReportController::class, 'update'])->name('community-reports.update');

    // Membership: prices, benefits, members and gifts
    Route::get('/membership', [Admin\MembershipController::class, 'index'])->name('membership');
    Route::put('/membership', [Admin\MembershipController::class, 'save'])->name('membership.save');
    Route::post('/membership/grant', [Admin\MembershipController::class, 'grant'])->name('membership.grant');
    Route::post('/membership/{membership}/end', [Admin\MembershipController::class, 'end'])->whereNumber('membership')->name('membership.end');
    Route::post('/membership/gifts/{gift}/resend', [Admin\MembershipController::class, 'resend'])->whereNumber('gift')->name('membership.resend');

    // The Storytellers room: what readers sent, and the office's own stories and people
    Route::controller(Admin\StorytellersController::class)->prefix('storytellers')->group(function () {
        Route::get('/', 'index')->name('storytellers');
        Route::get('/stories/create', 'create')->name('storytellers.create');
        Route::post('/stories', 'store')->name('storytellers.store');
        Route::get('/stories/{story}', 'edit')->whereNumber('story')->name('storytellers.story');
        Route::put('/stories/{story}', 'update')->whereNumber('story')->name('storytellers.update');
        Route::get('/stories/{story}/picture', 'picture')->whereNumber('story')->name('storytellers.picture');
        Route::post('/stories/{story}/publish', 'publish')->whereNumber('story')->name('storytellers.publish');
        Route::post('/stories/{story}/unpublish', 'unpublish')->whereNumber('story')->name('storytellers.unpublish');
        Route::post('/stories/{story}/refuse', 'refuse')->whereNumber('story')->name('storytellers.refuse');
        Route::post('/stories/{story}/remove', 'remove')->whereNumber('story')->name('storytellers.remove');
        Route::post('/refuse', 'refuseMany')->name('storytellers.refuse-many');
        Route::post('/leftovers', 'leftovers')->name('storytellers.leftovers');
        Route::get('/people/{person}/picture', 'portrait')->whereNumber('person')->name('storytellers.person.picture');
        Route::get('/people/{person}', 'person')->whereNumber('person')->name('storytellers.person');
        Route::put('/people/{person}', 'updatePerson')->whereNumber('person')->name('storytellers.person.update');
        Route::delete('/people/{person}', 'removePerson')->whereNumber('person')->name('storytellers.person.remove');
    });

    // The shop: orders, delivery prices, and the products
    Route::match(['get', 'post'], '/search', Admin\SearchController::class)->middleware('throttle:60,1,office-search')->name('search');
    // Buyers' returns
    Route::get('/shop/returns', [Admin\ShopReturnController::class, 'index'])->name('shop.returns');
    Route::get('/shop/returns/rules', [Admin\ShopReturnController::class, 'rules'])->name('shop.returns.rules');
    Route::put('/shop/returns/rules', [Admin\ShopReturnController::class, 'saveRules']);
    Route::get('/shop/returns/{return}', [Admin\ShopReturnController::class, 'show'])->whereNumber('return')->name('shop.returns.show');
    Route::get('/shop/returns/{return}/label', [Admin\ShopReturnController::class, 'label'])->whereNumber('return')->name('shop.returns.label');
    Route::get('/shop/returns/{return}/photo/{photo}', [Admin\ShopReturnController::class, 'photo'])->whereNumber('return')->whereUuid('photo')->name('shop.returns.photo');
    Route::post('/shop/returns/{return}/{step}', [Admin\ShopReturnController::class, 'step'])->whereNumber('return')->whereIn('step', ['approve', 'refuse', 'received', 'inspect', 'money', 'replace', 'close'])->name('shop.returns.step');
    // Messages of buyers
    Route::get('/shop/tickets', [Admin\ShopTicketController::class, 'index'])->name('shop.tickets');
    Route::get('/shop/tickets/{ticket}', [Admin\ShopTicketController::class, 'show'])->whereNumber('ticket')->name('shop.tickets.show');
    Route::post('/shop/tickets/{ticket}', [Admin\ShopTicketController::class, 'write'])->whereNumber('ticket')->name('shop.tickets.write');
    Route::put('/shop/tickets/{ticket}', [Admin\ShopTicketController::class, 'update'])->whereNumber('ticket')->name('shop.tickets.update');
    Route::get('/shop/tickets/{ticket}/photo/{photo}', [Admin\ShopTicketController::class, 'photo'])->whereNumber('ticket')->whereUuid('photo')->name('shop.tickets.photo');
    Route::get('/shop/orders/{order}/message', [Admin\ShopTicketController::class, 'create'])->whereNumber('order')->name('shop.tickets.new');
    Route::post('/shop/orders/{order}/message', [Admin\ShopTicketController::class, 'store'])->whereNumber('order')->middleware('throttle:30,1')->name('shop.tickets.store');
    Route::get('/shop/care', [Admin\ShopTicketController::class, 'care'])->name('shop.care');
    Route::put('/shop/care', [Admin\ShopTicketController::class, 'saveCare']);
    Route::post('/shop/ready', [Admin\ShopTicketController::class, 'saveReady'])->name('shop.ready.store');
    Route::put('/shop/ready/{answer}', [Admin\ShopTicketController::class, 'saveReady'])->whereNumber('answer')->name('shop.ready.update');
    Route::delete('/shop/ready/{answer}', [Admin\ShopTicketController::class, 'removeReady'])->whereNumber('answer')->name('shop.ready.destroy');
    // One page about each buyer
    Route::get('/shop/customers', [Admin\ShopCustomerController::class, 'index'])->name('shop.customers');
    Route::post('/shop/customers', [Admin\ShopCustomerController::class, 'find'])->middleware('throttle:60,1,shop-customers')->name('shop.customers.find');
    Route::prefix('/shop/customers/{customer}')->where(['customer' => '[0-9a-f]{64}'])->group(function () {
        Route::get('/', [Admin\ShopCustomerController::class, 'show'])->name('shop.customers.show');
        Route::post('/notes', [Admin\ShopCustomerController::class, 'note'])->name('shop.customers.note');
        Route::delete('/notes/{note}', [Admin\ShopCustomerController::class, 'forgetNote'])->whereNumber('note')->name('shop.customers.note.destroy');
        Route::post('/tags', [Admin\ShopCustomerController::class, 'tag'])->name('shop.customers.tag');
        Route::delete('/tags', [Admin\ShopCustomerController::class, 'untag'])->name('shop.customers.untag');
    });
    // Stock, counting, suppliers and purchases
    Route::get('/shop/stock', [Admin\StockController::class, 'index'])->name('shop.stock');
    Route::get('/shop/stock.csv', [Admin\StockController::class, 'csv'])->middleware('throttle:20,1,shop-stock')->name('shop.stock.csv');
    Route::get('/shop/stock-history.csv', [Admin\StockController::class, 'history'])->middleware('throttle:20,1,shop-stock')->name('shop.stock.history');
    Route::get('/shop/{product}/stock', [Admin\StockController::class, 'show'])->whereNumber('product')->name('shop.stock.product');
    Route::post('/shop/{product}/stock', [Admin\StockController::class, 'change'])->whereNumber('product')->name('shop.stock.change');
    Route::put('/shop/{product}/stock', [Admin\StockController::class, 'settings'])->whereNumber('product')->name('shop.stock.settings');
    Route::put('/shop/shelves/{level}', [Admin\StockController::class, 'shelf'])->whereNumber('level')->name('shop.stock.shelf');
    Route::post('/shop/places', [Admin\StockController::class, 'addPlace'])->name('shop.places.store');
    Route::put('/shop/places/{place}', [Admin\StockController::class, 'renamePlace'])->whereNumber('place')->name('shop.places.update');
    Route::delete('/shop/places/{place}', [Admin\StockController::class, 'removePlace'])->whereNumber('place')->name('shop.places.destroy');
    Route::get('/shop/counts', [Admin\StocktakeController::class, 'index'])->name('shop.counts');
    Route::post('/shop/counts', [Admin\StocktakeController::class, 'store'])->name('shop.counts.store');
    Route::get('/shop/counts/{count}', [Admin\StocktakeController::class, 'show'])->whereNumber('count')->name('shop.counts.show');
    Route::put('/shop/counts/{count}', [Admin\StocktakeController::class, 'save'])->whereNumber('count')->name('shop.counts.save');
    Route::post('/shop/counts/{count}/close', [Admin\StocktakeController::class, 'close'])->whereNumber('count')->name('shop.counts.close');
    Route::delete('/shop/counts/{count}', [Admin\StocktakeController::class, 'destroy'])->whereNumber('count')->name('shop.counts.destroy');
    Route::get('/shop/suppliers', [Admin\SupplierController::class, 'index'])->name('shop.suppliers');
    Route::post('/shop/suppliers', [Admin\SupplierController::class, 'store'])->name('shop.suppliers.store');
    Route::get('/shop/suppliers/{supplier}', [Admin\SupplierController::class, 'edit'])->whereNumber('supplier')->name('shop.suppliers.edit');
    Route::put('/shop/suppliers/{supplier}', [Admin\SupplierController::class, 'update'])->whereNumber('supplier')->name('shop.suppliers.update');
    Route::post('/shop/suppliers/{supplier}/products', [Admin\SupplierController::class, 'product'])->whereNumber('supplier')->name('shop.suppliers.product');
    Route::delete('/shop/suppliers/{supplier}/products/{line}', [Admin\SupplierController::class, 'forget'])->whereNumber('supplier')->whereNumber('line')->name('shop.suppliers.forget');
    // Supplier records, supplier orders, production, and the suppliers' own page
    Route::post('/shop/suppliers/{supplier}/files', [Admin\SupplierRecordController::class, 'addFile'])->whereNumber('supplier')->middleware('throttle:30,1')->name('shop.suppliers.files.store');
    Route::get('/shop/suppliers/{supplier}/files/{file}', [Admin\SupplierRecordController::class, 'file'])->whereNumber(['supplier', 'file'])->name('shop.suppliers.files.show');
    Route::delete('/shop/suppliers/{supplier}/files/{file}', [Admin\SupplierRecordController::class, 'removeFile'])->whereNumber(['supplier', 'file'])->name('shop.suppliers.files.destroy');
    Route::put('/shop/suppliers/{supplier}/bank', [Admin\SupplierRecordController::class, 'bank'])->whereNumber('supplier')->name('shop.suppliers.bank');
    Route::post('/shop/suppliers/{supplier}/bank', [Admin\SupplierRecordController::class, 'showBank'])->whereNumber('supplier')->middleware('throttle:30,1')->name('shop.suppliers.bank.show');
    Route::post('/shop/suppliers/{supplier}/list', [Admin\SupplierRecordController::class, 'list'])->whereNumber('supplier')->middleware('throttle:10,1')->name('shop.suppliers.list');
    Route::post('/shop/suppliers/{supplier}/people', [Admin\SupplierRecordController::class, 'addPerson'])->whereNumber('supplier')->name('shop.suppliers.people.store');
    Route::delete('/shop/suppliers/{supplier}/people/{user}', [Admin\SupplierRecordController::class, 'removePerson'])->whereNumber(['supplier', 'user'])->name('shop.suppliers.people.destroy');
    Route::get('/shop/orders/{order}/supply', [Admin\SupplierOrderController::class, 'plan'])->whereNumber('order')->name('shop.order.supply');
    Route::post('/shop/orders/{order}/supply', [Admin\SupplierOrderController::class, 'split'])->whereNumber('order')->name('shop.order.split');
    Route::post('/shop/orders/{order}/production', [Admin\ProductionController::class, 'start'])->whereNumber('order')->name('shop.order.production');
    Route::get('/shop/supplier-orders', [Admin\SupplierOrderController::class, 'index'])->name('shop.supplier-orders');
    Route::put('/shop/supplier-orders/settings', [Admin\SupplierOrderController::class, 'settings'])->name('shop.supplier-orders.settings');
    Route::get('/shop/supplier-orders/{supplierOrder}', [Admin\SupplierOrderController::class, 'show'])->whereNumber('supplierOrder')->name('shop.supplier-orders.show');
    Route::put('/shop/supplier-orders/{supplierOrder}', [Admin\SupplierOrderController::class, 'update'])->whereNumber('supplierOrder')->name('shop.supplier-orders.update');
    Route::delete('/shop/supplier-orders/{supplierOrder}/lines/{line}', [Admin\SupplierOrderController::class, 'dropLine'])->whereNumber(['supplierOrder', 'line'])->name('shop.supplier-orders.unline');
    Route::get('/shop/supplier-orders/{supplierOrder}/sheet', [Admin\SupplierOrderController::class, 'sheet'])->whereNumber('supplierOrder')->name('shop.supplier-orders.sheet');
    Route::get('/shop/supplier-orders/{supplierOrder}/order.csv', [Admin\SupplierOrderController::class, 'csv'])->whereNumber('supplierOrder')->middleware('throttle:60,1,supplier-order')->name('shop.supplier-orders.csv');
    Route::put('/shop/supplier-orders/{supplierOrder}/invoice', [Admin\SupplierOrderController::class, 'invoice'])->whereNumber('supplierOrder')->name('shop.supplier-orders.invoice');
    Route::post('/shop/supplier-orders/{supplierOrder}/problem', [Admin\SupplierOrderController::class, 'problem'])->whereNumber('supplierOrder')->name('shop.supplier-orders.problem');
    Route::post('/shop/supplier-orders/{supplierOrder}/{step}', [Admin\SupplierOrderController::class, 'step'])->whereNumber('supplierOrder')->whereIn('step', ['approve', 'reopen', 'send', 'confirm', 'dispatch', 'arrived', 'refused', 'cancel'])->name('shop.supplier-orders.step');
    Route::get('/shop/production', [Admin\ProductionController::class, 'index'])->name('shop.production');
    Route::get('/shop/production.csv', [Admin\ProductionController::class, 'csv'])->middleware('throttle:20,1,shop-production')->name('shop.production.csv');
    Route::post('/shop/production/sample', [Admin\ProductionController::class, 'sample'])->name('shop.production.sample');
    Route::get('/shop/production/{job}', [Admin\ProductionController::class, 'show'])->whereNumber('job')->name('shop.production.show');
    Route::put('/shop/production/{job}', [Admin\ProductionController::class, 'update'])->whereNumber('job')->name('shop.production.update');
    Route::get('/shop/production/{job}/sheet', [Admin\ProductionController::class, 'sheet'])->whereNumber('job')->name('shop.production.sheet');
    Route::get('/shop/production/{job}/files/{side}/{type}', [Admin\ProductionController::class, 'file'])->whereNumber('job')->where('side', '[a-z_]{1,20}')->whereIn('type', ['picture', 'png', 'svg', 'pdf'])->name('shop.production.file');
    Route::get('/shop/production/{job}/photos/{file}', [Admin\ProductionController::class, 'photo'])->whereNumber(['job', 'file'])->name('shop.production.photo');
    Route::post('/shop/production/{job}/check', [Admin\ProductionController::class, 'check'])->whereNumber('job')->middleware('throttle:30,1')->name('shop.production.check');
    Route::post('/shop/production/{job}/again', [Admin\ProductionController::class, 'again'])->whereNumber('job')->name('shop.production.again');
    Route::put('/shop/production/{job}/cost', [Admin\ProductionController::class, 'cost'])->whereNumber('job')->name('shop.production.cost');
    Route::post('/shop/production/{job}/{step}', [Admin\ProductionController::class, 'step'])->whereNumber('job')->whereIn('step', ['waiting', 'making', 'made', 'failed', 'cancelled'])->name('shop.production.step');
    Route::get('/shop/{product}/making', [Admin\ProductionController::class, 'making'])->whereNumber('product')->name('shop.making');
    Route::put('/shop/{product}/making', [Admin\ProductionController::class, 'saveMaking'])->whereNumber('product')->name('shop.making.save');
    Route::get('/supply', [Admin\SupplyPortalController::class, 'index'])->name('supply');
    Route::get('/supply/{id}', [Admin\SupplyPortalController::class, 'show'])->whereNumber('id')->name('supply.show');
    Route::get('/supply/{id}/order.csv', [Admin\SupplyPortalController::class, 'csv'])->whereNumber('id')->middleware('throttle:60,1,supply')->name('supply.csv');
    Route::post('/supply/{id}/{step}', [Admin\SupplyPortalController::class, 'step'])->whereNumber('id')->whereIn('step', ['confirm', 'dispatch', 'refused'])->middleware('throttle:60,1')->name('supply.step');
    Route::get('/supply/{id}/jobs/{job}/files/{side}/{type}', [Admin\SupplyPortalController::class, 'file'])->whereNumber(['id', 'job'])->where('side', '[a-z_]{1,20}')->whereIn('type', ['picture', 'png', 'svg', 'pdf'])->name('supply.file');
    Route::post('/supply/{id}/jobs/{job}/{step}', [Admin\SupplyPortalController::class, 'job'])->whereNumber(['id', 'job'])->whereIn('step', ['waiting', 'making', 'made'])->middleware('throttle:60,1')->name('supply.job');

    Route::get('/shop/purchases', [Admin\PurchaseController::class, 'index'])->name('shop.purchases');
    Route::post('/shop/purchases', [Admin\PurchaseController::class, 'store'])->name('shop.purchases.store');
    Route::get('/shop/purchases/{purchase}', [Admin\PurchaseController::class, 'show'])->whereNumber('purchase')->name('shop.purchases.show');
    Route::put('/shop/purchases/{purchase}', [Admin\PurchaseController::class, 'update'])->whereNumber('purchase')->name('shop.purchases.update');
    Route::post('/shop/purchases/{purchase}/lines', [Admin\PurchaseController::class, 'line'])->whereNumber('purchase')->name('shop.purchases.line');
    Route::delete('/shop/purchases/{purchase}/lines/{line}', [Admin\PurchaseController::class, 'removeLine'])->whereNumber('purchase')->whereNumber('line')->name('shop.purchases.unline');
    Route::post('/shop/purchases/{purchase}/ordered', [Admin\PurchaseController::class, 'ordered'])->whereNumber('purchase')->name('shop.purchases.ordered');
    Route::post('/shop/purchases/{purchase}/receive', [Admin\PurchaseController::class, 'receive'])->whereNumber('purchase')->name('shop.purchases.receive');
    Route::post('/shop/purchases/{purchase}/close', [Admin\PurchaseController::class, 'close'])->whereNumber('purchase')->name('shop.purchases.close');
    Route::delete('/shop/purchases/{purchase}', [Admin\PurchaseController::class, 'destroy'])->whereNumber('purchase')->name('shop.purchases.destroy');
    Route::controller(Admin\ShopBooksController::class)->prefix('/shop/books')->name('shop.books')->group(function () {
        Route::get('', 'index');
        Route::get('/figures.csv', 'csv')->middleware('throttle:20,1,shop-books')->name('.csv');
        Route::get('/entries', 'entries')->name('.entries');
        Route::get('/entries.csv', 'entriesCsv')->middleware('throttle:20,1,shop-books')->name('.entries.csv');
        Route::post('/run', 'run')->middleware('throttle:10,1')->name('.run');
        Route::post('/close', 'close')->middleware('throttle:10,1')->name('.close');
        Route::get('/profit', 'profit')->name('.profit');
        Route::put('/margins', 'margins')->name('.margins');
        Route::get('/compare', 'compare')->name('.compare');
        Route::post('/compare', 'compared')->middleware('throttle:20,1')->name('.compared');
    });
    Route::controller(Admin\ShopBookCostsController::class)->prefix('/shop/books')->name('shop.books.')->group(function () {
        Route::get('/costs', 'index')->name('costs');
        Route::post('/costs', 'store')->middleware('throttle:60,1')->name('costs.store');
        Route::delete('/costs/{note}', 'withdraw')->whereNumber('note')->name('costs.withdraw');
        Route::get('/missing', 'missing')->name('missing');
        Route::post('/pieces/{item}', 'pieces')->whereNumber('item')->middleware('throttle:60,1')->name('pieces');
        Route::post('/missing/lost/{movement}', 'lost')->whereNumber('movement')->middleware('throttle:60,1')->name('missing.lost');
        Route::post('/missing/delivery/{purchase}', 'delivery')->whereNumber('purchase')->middleware('throttle:60,1')->name('missing.delivery');
        Route::post('/missing/dispute/{attempt}', 'dispute')->whereNumber('attempt')->middleware('throttle:60,1')->name('missing.dispute');
    });
    Route::controller(Admin\ShopDocumentController::class)->prefix('/shop')->name('shop.')->group(function () {
        Route::get('/papers', 'index')->name('papers');
        Route::get('/papers/{document}', 'show')->whereNumber('document')->name('papers.show');
        Route::get('/papers/{document}/pdf', 'pdf')->whereNumber('document')->middleware('throttle:60,1')->name('papers.pdf');
        Route::post('/papers/{document}/send', 'send')->whereNumber('document')->middleware('throttle:10,1')->name('papers.send');
        Route::post('/orders/{order}/invoice', 'invoice')->whereNumber('order')->middleware('throttle:10,1')->name('order.invoice');
        Route::get('/seller', 'seller')->name('seller');
        Route::put('/seller', 'saveSeller')->name('seller.save');
        Route::put('/seller/keep', 'keep')->name('seller.keep');
    });
    Route::get('/shop/today', Admin\ShopTodayController::class)->name('shop.today');
    Route::get('/shop/figures', [Admin\ShopFiguresController::class, 'index'])->name('shop.figures');
    Route::get('/shop/figures.csv', [Admin\ShopFiguresController::class, 'csv'])->middleware('throttle:20,1,shop-figures')->name('shop.figures.csv');
    Route::get('/shop/orders', [Admin\ShopOrderController::class, 'index'])->name('shop.orders');
    Route::post('/shop/orders/find', [Admin\ShopOrderController::class, 'index'])->name('shop.orders.find');
    // Working on orders: notes, tags, holds, corrections, and small steps for several of them
    Route::controller(Admin\ShopOrderDeskController::class)->prefix('/shop')->name('shop.')->group(function () {
        Route::get('/orders.csv', 'csv')->middleware('throttle:20,1,shop-orders-csv')->name('orders.csv');
        Route::get('/orders/pick', 'pick')->name('orders.pick');
        Route::post('/orders/together', 'together')->middleware('throttle:30,1,shop-orders-together')->name('orders.together');
        Route::prefix('/orders/{order}')->whereNumber('order')->group(function () {
            Route::post('/notes', 'note')->name('order.note');
            Route::delete('/notes/{note}', 'forgetNote')->whereNumber('note')->name('order.note.forget');
            Route::post('/tags', 'tag')->name('order.tag');
            Route::delete('/tags', 'untag')->name('order.untag');
            Route::post('/colleague', 'assign')->name('order.assign');
            Route::post('/hold', 'hold')->name('order.hold');
            Route::post('/release', 'release')->name('order.release');
            Route::put('/address', 'address')->name('order.address');
            Route::put('/items/{item}/size', 'size')->whereNumber('item')->withoutScopedBindings()->name('order.size');
        });
    });
    Route::get('/shop/orders/{order}', [Admin\ShopOrderController::class, 'show'])->whereNumber('order')->name('shop.order');
    Route::get('/shop/orders/{order}/design/{item}/{side}/{type}', [Admin\ShopOrderController::class, 'design'])->whereNumber('order')->whereNumber('item')->where('side', '[a-z_]{1,20}')->whereIn('type', ['picture', 'png', 'svg', 'pdf'])->withoutScopedBindings()->name('shop.order.design');
    Route::post('/shop/orders/{order}/prints', [Admin\ShopOrderController::class, 'prints'])->whereNumber('order')->middleware('throttle:10,1')->name('shop.order.prints');
    Route::post('/shop/orders/{order}/sent', [Admin\ShopOrderController::class, 'sent'])->whereNumber('order')->name('shop.order.sent');
    Route::post('/shop/orders/{order}/cancel', [Admin\ShopOrderController::class, 'cancel'])->whereNumber('order')->name('shop.order.cancel');
    Route::post('/shop/orders/{order}/refunded', [Admin\ShopOrderController::class, 'refunded'])->whereNumber('order')->name('shop.order.refunded');
    Route::post('/shop/orders/{order}/resend', [Admin\ShopOrderController::class, 'resend'])->whereNumber('order')->middleware('throttle:10,1')->name('shop.order.resend');
    // Payments and refunds
    Route::get('/shop/payments', [Admin\ShopPaymentController::class, 'index'])->name('shop.payments');
    Route::post('/shop/payments/find', [Admin\ShopPaymentController::class, 'index'])->name('shop.payments.find');
    Route::put('/shop/payments/limit', [Admin\ShopPaymentController::class, 'limit'])->name('shop.payments.limit');
    Route::post('/shop/payments/{payment}/check', [Admin\ShopPaymentController::class, 'check'])->whereNumber('payment')->middleware('throttle:20,1,shop-payment')->name('shop.payments.check');
    Route::post('/shop/orders/{order}/refunds', [Admin\ShopRefundController::class, 'ask'])->whereNumber('order')->name('shop.refunds.ask');
    Route::post('/shop/refunds/{refund}/send', [Admin\ShopRefundController::class, 'send'])->whereNumber('refund')->middleware('throttle:20,1,shop-refund')->name('shop.refunds.send');
    Route::post('/shop/refunds/{refund}/check', [Admin\ShopRefundController::class, 'check'])->whereNumber('refund')->middleware('throttle:20,1,shop-payment')->name('shop.refunds.check');
    Route::post('/shop/refunds/{refund}/close', [Admin\ShopRefundController::class, 'close'])->whereNumber('refund')->name('shop.refunds.close');
    Route::post('/shop/refunds/{refund}/decline', [Admin\ShopRefundController::class, 'decline'])->whereNumber('refund')->name('shop.refunds.decline');
    // Marketing: points, partners, reviews, questions and answers
    Route::get('/shop/points', [Admin\ShopRewardsController::class, 'points'])->name('shop.points');
    Route::put('/shop/points', [Admin\ShopRewardsController::class, 'savePoints'])->name('shop.points.update');
    Route::post('/shop/points/change', [Admin\ShopRewardsController::class, 'changePoints'])->middleware('throttle:30,1')->name('shop.points.change');
    Route::get('/shop/partners', [Admin\ShopRewardsController::class, 'partners'])->name('shop.partners');
    Route::put('/shop/partners', [Admin\ShopRewardsController::class, 'savePartners'])->name('shop.partners.update');
    Route::put('/shop/partners/{partner}', [Admin\ShopRewardsController::class, 'decidePartner'])->whereNumber('partner')->name('shop.partners.decide');
    Route::post('/shop/partners/{partner}/paid', [Admin\ShopRewardsController::class, 'paid'])->whereNumber('partner')->name('shop.partners.paid');
    Route::put('/shop/commissions/{commission}', [Admin\ShopRewardsController::class, 'decideCommission'])->whereNumber('commission')->name('shop.commissions.decide');
    Route::get('/shop/reviews', [Admin\ShopCareController::class, 'reviews'])->name('shop.reviews');
    Route::put('/shop/reviews/{review}', [Admin\ShopCareController::class, 'decide'])->whereNumber('review')->name('shop.reviews.decide');
    Route::get('/shop/questions', [Admin\ShopCareController::class, 'questions'])->name('shop.questions');
    Route::post('/shop/questions', [Admin\ShopCareController::class, 'ask'])->name('shop.questions.store');
    Route::put('/shop/questions/{question}', [Admin\ShopCareController::class, 'change'])->whereNumber('question')->name('shop.questions.update');
    Route::delete('/shop/questions/{question}', [Admin\ShopCareController::class, 'remove'])->whereNumber('question')->name('shop.questions.destroy');
    Route::get('/shop/search', [Admin\ShopSearchController::class, 'show'])->name('shop.search');
    Route::put('/shop/search', [Admin\ShopSearchController::class, 'update'])->name('shop.search.update');
    Route::put('/shop/search/first', [Admin\ShopSearchController::class, 'first'])->name('shop.search.first');
    Route::get('/shop/checkout', [Admin\CheckoutSettingsController::class, 'edit'])->name('shop.checkout');
    Route::put('/shop/checkout', [Admin\CheckoutSettingsController::class, 'update'])->name('shop.checkout.update');
    // Delivery zones, collecting, carriers, parcels and their papers
    Route::get('/shop/delivery', [Admin\DeliveryController::class, 'index'])->name('shop.delivery');
    Route::put('/shop/delivery', [Admin\DeliveryController::class, 'update'])->name('shop.delivery.update');
    Route::get('/shop/delivery/new', [Admin\DeliveryController::class, 'zone'])->name('shop.delivery.zone.new');
    Route::post('/shop/delivery', [Admin\DeliveryController::class, 'store'])->name('shop.delivery.zone.store');
    Route::get('/shop/delivery/{zone}', [Admin\DeliveryController::class, 'zone'])->where('zone', '[a-z0-9]{4,12}')->name('shop.delivery.zone');
    Route::put('/shop/delivery/{zone}', [Admin\DeliveryController::class, 'store'])->where('zone', '[a-z0-9]{4,12}')->name('shop.delivery.zone.update');
    Route::delete('/shop/delivery/{zone}', [Admin\DeliveryController::class, 'destroy'])->where('zone', '[a-z0-9]{4,12}')->name('shop.delivery.zone.destroy');
    Route::get('/shop/{product}/label', [Admin\ProductLabelController::class, 'edit'])->whereNumber('product')->name('shop.label');
    Route::put('/shop/{product}/label', [Admin\ProductLabelController::class, 'update'])->whereNumber('product')->name('shop.label.update');
    Route::get('/shop/size-tables', [Admin\SizeChartController::class, 'index'])->name('shop.sizes');
    Route::post('/shop/size-tables', [Admin\SizeChartController::class, 'store'])->name('shop.sizes.store');
    Route::put('/shop/size-tables/{chart}', [Admin\SizeChartController::class, 'update'])->whereNumber('chart')->name('shop.sizes.update');
    Route::delete('/shop/size-tables/{chart}', [Admin\SizeChartController::class, 'destroy'])->whereNumber('chart')->name('shop.sizes.destroy');
    Route::get('/shop/countries', [Admin\ShopCountryController::class, 'index'])->name('shop.countries');
    Route::put('/shop/countries', [Admin\ShopCountryController::class, 'update'])->name('shop.countries.update');
    Route::post('/shop/countries/{market}', [Admin\ShopCountryController::class, 'market'])->whereAlpha('market')->name('shop.countries.market');
    Route::put('/shop/countries/{market}', [Admin\ShopCountryController::class, 'facts'])->whereAlpha('market')->name('shop.countries.facts');
    Route::get('/shop/recalls', [Admin\ShopRecallController::class, 'index'])->name('shop.recalls');
    Route::post('/shop/recalls', [Admin\ShopRecallController::class, 'store'])->name('shop.recalls.store');
    Route::get('/shop/recalls/{recall}', [Admin\ShopRecallController::class, 'show'])->whereNumber('recall')->name('shop.recalls.show');
    Route::put('/shop/recalls/{recall}', [Admin\ShopRecallController::class, 'update'])->whereNumber('recall')->name('shop.recalls.update');
    Route::delete('/shop/recalls/{recall}', [Admin\ShopRecallController::class, 'destroy'])->whereNumber('recall')->name('shop.recalls.destroy');
    Route::post('/shop/recalls/{recall}/publish', [Admin\ShopRecallController::class, 'publish'])->whereNumber('recall')->name('shop.recalls.publish');
    Route::post('/shop/recalls/{recall}/tell', [Admin\ShopRecallController::class, 'tell'])->whereNumber('recall')->middleware('throttle:10,1')->name('shop.recalls.tell');
    Route::post('/shop/recalls/{recall}/end', [Admin\ShopRecallController::class, 'end'])->whereNumber('recall')->name('shop.recalls.end');
    Route::get('/shop/makers', [Admin\ShopMakerController::class, 'index'])->name('shop.makers');
    Route::post('/shop/makers', [Admin\ShopMakerController::class, 'store'])->name('shop.makers.store');
    Route::put('/shop/makers/{maker}', [Admin\ShopMakerController::class, 'update'])->whereNumber('maker')->name('shop.makers.update');
    Route::delete('/shop/makers/{maker}', [Admin\ShopMakerController::class, 'destroy'])->whereNumber('maker')->name('shop.makers.destroy');
    // Files with the products for other sites (App\Services\Shop\Channels)
    Route::controller(Admin\ShopChannelController::class)->prefix('/shop/channels')->group(function () {
        Route::get('/', 'index')->name('shop.channels');
        Route::get('/{channel}', 'show')->where('channel', '[a-z]{1,20}')->name('shop.channel');
        Route::put('/{channel}', 'update')->where('channel', '[a-z]{1,20}')->name('shop.channel.update');
        Route::post('/{channel}/address', 'address')->where('channel', '[a-z]{1,20}')->name('shop.channel.address');
        Route::get('/{channel}/file', 'file')->where('channel', '[a-z]{1,20}')->name('shop.channel.file');
        Route::put('/{channel}/products/{product}', 'product')->where('channel', '[a-z]{1,20}')->whereNumber('product')->name('shop.channel.product');
    });
    // Companies that buy many pieces, their price lists and offers (App\Services\Shop\Wholesale)
    Route::controller(Admin\ShopWholesaleController::class)->prefix('/shop/wholesale')->group(function () {
        Route::get('/', 'index')->name('shop.wholesale');
        Route::put('/', 'words')->name('shop.wholesale.words');
        Route::get('/companies/{company}', 'company')->whereNumber('company')->name('shop.company');
        Route::put('/companies/{company}', 'decide')->whereNumber('company')->name('shop.company.decide');
        Route::post('/lists', 'store')->name('shop.price-list.store');
        Route::get('/lists/{list}', 'list')->whereNumber('list')->name('shop.price-list');
        Route::put('/lists/{list}', 'update')->whereNumber('list')->name('shop.price-list.update');
        Route::post('/lists/{list}', 'price')->whereNumber('list')->name('shop.price-list.price');
        Route::delete('/lists/{list}', 'destroy')->whereNumber('list')->name('shop.price-list.destroy');
        Route::delete('/lists/{list}/{line}', 'drop')->whereNumber(['list', 'line'])->name('shop.price-list.drop');
        Route::get('/quotes/{quote}', 'quote')->whereNumber('quote')->name('shop.quote');
        Route::put('/quotes/{quote}', 'offer')->whereNumber('quote')->name('shop.quote.offer');
    });
    // The owner's rules, and the regular work of the shop (App\Services\Shop\Rules)
    Route::controller(Admin\ShopRuleController::class)->group(function () {
        Route::get('/shop/rules', 'index')->name('shop.rules');
        Route::post('/shop/rules', 'store')->middleware('throttle:30,1')->name('shop.rules.store');
        Route::post('/shop/rules/runs/{run}/again', 'again')->whereNumber('run')->middleware('throttle:30,1')->name('shop.rules.again');
        Route::get('/shop/rules/{rule}', 'show')->whereNumber('rule')->name('shop.rules.show');
        Route::put('/shop/rules/{rule}', 'update')->whereNumber('rule')->name('shop.rules.update');
        Route::put('/shop/rules/{rule}/switch', 'turn')->whereNumber('rule')->name('shop.rules.turn');
        Route::delete('/shop/rules/{rule}', 'destroy')->whereNumber('rule')->name('shop.rules.destroy');
        Route::get('/shop/regular-work', 'work')->name('shop.work');
        Route::post('/shop/regular-work', 'start')->middleware('throttle:10,1')->name('shop.work.start');
    });
    // The file of a product, its versions and rules, and what one buyer may download
    Route::controller(Admin\ProductFileController::class)->group(function () {
        Route::get('/shop/{product}/files', 'edit')->whereNumber('product')->name('shop.files');
        Route::put('/shop/{product}/files', 'update')->whereNumber('product')->name('shop.files.update');
        Route::post('/shop/{product}/files', 'add')->whereNumber('product')->middleware('throttle:30,1')->name('shop.files.add');
        Route::put('/shop/{product}/files/{version}', 'useAgain')->whereNumber(['product', 'version'])->name('shop.files.use');
        Route::delete('/shop/{product}/files/{version}', 'destroy')->whereNumber(['product', 'version'])->name('shop.files.destroy');
        Route::put('/shop/orders/{order}/files/{item}', 'right')->whereNumber(['order', 'item'])->name('shop.order.file');
    });
    Route::get('/shop/{product}/parcel', [Admin\ProductParcelController::class, 'edit'])->whereNumber('product')->name('shop.parcel.product');
    Route::put('/shop/{product}/parcel', [Admin\ProductParcelController::class, 'update'])->whereNumber('product')->name('shop.parcel.product.update');
    Route::post('/shop/orders/{order}/parcels', [Admin\ParcelController::class, 'store'])->whereNumber('order')->name('shop.parcel.store');
    Route::put('/shop/parcels/{shipment}', [Admin\ParcelController::class, 'update'])->whereNumber('shipment')->name('shop.parcel.update');
    Route::post('/shop/parcels/{shipment}/status', [Admin\ParcelController::class, 'status'])->whereNumber('shipment')->name('shop.parcel.status');
    Route::get('/shop/parcels/{shipment}/{paper}', [Admin\ParcelController::class, 'paper'])->whereNumber('shipment')->whereIn('paper', ['packing', 'label', 'return', 'customs'])->name('shop.parcel.paper');
    Route::get('/shop/discounts', [Admin\DiscountController::class, 'index'])->name('shop.discounts');
    Route::post('/shop/discounts', [Admin\DiscountController::class, 'store'])->name('shop.discounts.store');
    Route::get('/shop/discounts/{discount}', [Admin\DiscountController::class, 'edit'])->whereNumber('discount')->name('shop.discounts.edit');
    Route::put('/shop/discounts/{discount}', [Admin\DiscountController::class, 'update'])->whereNumber('discount')->name('shop.discounts.update');
    Route::put('/shop/front', Admin\ShopFrontController::class)->name('shop.front');
    Route::put('/shop/switches', [Admin\ShopOrderController::class, 'switches'])->name('shop.switches');
    Route::put('/shop/settings', [Admin\ShopOrderController::class, 'settings'])->name('shop.settings');
    Route::post('/shop/file', [Admin\ProductController::class, 'file'])->middleware('throttle:300,1')->name('shop.file');
    Route::get('/shop', [Admin\ProductController::class, 'index'])->name('shop');
    Route::get('/shop/products.csv', [Admin\ProductController::class, 'csv'])->middleware('throttle:20,1,shop-products')->name('shop.products.csv');
    Route::post('/shop/products/import', [Admin\ProductController::class, 'import'])->middleware('throttle:10,1,shop-import')->name('shop.products.import');
    Route::controller(Admin\ShopContentController::class)->prefix('/shop/content')->where(['spot' => 'bar|front|collection-[0-9]{1,18}|page-[a-z0-9-]{1,140}'])->group(function () {
        Route::get('/', 'index')->name('shop.content');
        Route::post('/pages', 'pages')->middleware('throttle:30,1,shop-content')->name('shop.content.pages');
        Route::get('/{spot}', 'edit')->name('shop.content.edit');
        Route::put('/{spot}', 'save')->middleware('throttle:60,1,shop-content')->name('shop.content.save');
        Route::get('/{spot}/preview', 'preview')->name('shop.content.preview');
        Route::post('/{spot}/publish', 'publish')->middleware('throttle:30,1,shop-content')->name('shop.content.publish');
        Route::post('/{spot}/again/{version}', 'again')->whereNumber('version')->middleware('throttle:30,1,shop-content')->name('shop.content.again');
        Route::post('/{spot}/down', 'down')->name('shop.content.down');
        Route::delete('/{spot}/draft', 'drop')->name('shop.content.drop');
    });
    Route::controller(Admin\ShopCatalogueController::class)->prefix('/shop')->name('shop.')->group(function () {
        Route::get('/products/gaps', 'gaps')->name('gaps');
        Route::get('/{product}/preview', 'preview')->whereNumber('product')->name('preview');
    });
    Route::post('/shop/products/together', [Admin\ProductController::class, 'together'])->middleware('throttle:30,1,shop-together')->name('shop.products.together');
    Route::post('/shop/collections', [Admin\ProductCollectionController::class, 'store'])->name('shop.collections.store');
    Route::put('/shop/collections/{collection}', [Admin\ProductCollectionController::class, 'update'])->whereNumber('collection')->name('shop.collections.update');
    Route::delete('/shop/collections/{collection}', [Admin\ProductCollectionController::class, 'destroy'])->whereNumber('collection')->name('shop.collections.destroy');
    Route::post('/shop/{product}/archive', [Admin\ProductController::class, 'archive'])->whereNumber('product')->name('shop.archive');
    Route::post('/shop/{product}/restore', [Admin\ProductController::class, 'restore'])->whereNumber('product')->name('shop.restore');
    Route::post('/shop/{product}/copy', [Admin\ProductController::class, 'copy'])->whereNumber('product')->name('shop.copy');
    Route::get('/shop/create', [Admin\ProductController::class, 'create'])->name('shop.create');
    Route::post('/shop', [Admin\ProductController::class, 'store'])->middleware('throttle:30,1')->name('shop.store');
    Route::get('/shop/{product}/edit', [Admin\ProductController::class, 'edit'])->name('shop.edit');
    Route::get('/shop/{product}/studio', [Admin\StudioSettingsController::class, 'edit'])->whereNumber('product')->name('shop.studio');
    Route::put('/shop/{product}/studio', [Admin\StudioSettingsController::class, 'update'])->whereNumber('product')->middleware('throttle:30,1');
    Route::put('/shop/{product}', [Admin\ProductController::class, 'update'])->whereNumber('product')->middleware('throttle:30,1')->name('shop.update');
    Route::delete('/shop/{product}', [Admin\ProductController::class, 'destroy'])->name('shop.destroy');

    // Advertising manager
    Route::get('/ads', [Admin\AdController::class, 'index'])->name('ads');
    Route::get('/ads/campaigns/create', [Admin\AdController::class, 'create'])->name('ads.create');
    Route::post('/ads/campaigns', [Admin\AdController::class, 'store'])->name('ads.store');
    Route::get('/ads/campaigns/{campaign}', [Admin\AdController::class, 'edit'])->name('ads.campaign');
    Route::put('/ads/campaigns/{campaign}', [Admin\AdController::class, 'update'])->name('ads.update');
    Route::post('/ads/campaigns/{campaign}/{action}', [Admin\AdController::class, 'transition'])
        ->whereIn('action', ['submit', 'approve', 'reject', 'pause', 'resume', 'end'])->name('ads.transition');
    Route::get('/ads/campaigns/{campaign}/report.csv', [Admin\AdController::class, 'export'])->name('ads.export');
    Route::post('/ads/campaigns/{campaign}/creatives', [Admin\AdController::class, 'storeCreative'])->name('ads.creatives.store');
    Route::get('/ads/creatives/{creative}/preview', [Admin\AdController::class, 'previewCreative'])->name('ads.creatives.preview');
    Route::post('/ads/creatives/{creative}/{decision}', [Admin\AdController::class, 'decideCreative'])->whereIn('decision', ['approve', 'reject'])->name('ads.creatives.decide');
    Route::post('/ads/advertisers', [Admin\AdController::class, 'storeAdvertiser'])->name('ads.advertisers.store');
    Route::put('/ads/advertisers/{advertiser}', [Admin\AdController::class, 'updateAdvertiser'])->name('ads.advertisers.update');
    Route::get('/ads/invoices', [Admin\AdController::class, 'invoices'])->name('ads.invoices');
    Route::post('/ads/invoices', [Admin\AdController::class, 'storeInvoice'])->name('ads.invoices.store');
    Route::get('/ads/invoices/{invoice}', [Admin\AdController::class, 'invoice'])->name('ads.invoice');
    Route::post('/ads/invoices/{invoice}/{action}', [Admin\AdController::class, 'invoiceStatus'])->whereIn('action', ['issue', 'paid', 'void'])->name('ads.invoices.status');
    // Advertiser portal accounts, sponsored-article requests and revenue (advertiser portal, 2026-12-14)
    Route::post('/ads/advertisers/{advertiser}/invitations', [Admin\AdvertiserAccountController::class, 'invite'])->middleware('throttle:20,1')->name('ads.advertisers.invite');
    Route::post('/ads/advertiser-invitations/{invitation}/revoke', [Admin\AdvertiserAccountController::class, 'revoke'])->name('ads.advertisers.invitations.revoke');
    Route::post('/ads/advertisers/{advertiser}/members/{user}/remove', [Admin\AdvertiserAccountController::class, 'remove'])->name('ads.advertisers.members.remove');
    Route::post('/ads/advertisers/{advertiser}/members/{user}/restore', [Admin\AdvertiserAccountController::class, 'restore'])->name('ads.advertisers.members.restore');
    Route::get('/ads/sponsored', [Admin\SponsoredRequestController::class, 'index'])->name('ads.sponsored');
    Route::post('/ads/sponsored/{sponsored}/draft', [Admin\SponsoredRequestController::class, 'draft'])->name('ads.sponsored.draft');
    Route::post('/ads/sponsored/{sponsored}/decline', [Admin\SponsoredRequestController::class, 'decline'])->name('ads.sponsored.decline');
    Route::get('/ads/revenue', [Admin\AdRevenueController::class, 'index'])->name('ads.revenue');

    // Standards: complaints, legal register, retention schedule
    Route::get('/complaints', [Admin\ComplianceController::class, 'complaints'])->name('complaints');
    Route::get('/complaints/{complaint}', [Admin\ComplianceController::class, 'complaint'])->name('complaints.show');
    Route::put('/complaints/{complaint}', [Admin\ComplianceController::class, 'updateComplaint'])->name('complaints.update');
    Route::get('/legal', [Admin\ComplianceController::class, 'legal'])->name('legal');
    Route::post('/legal', [Admin\ComplianceController::class, 'storeLegal'])->name('legal.store');
    Route::put('/legal/{matter}', [Admin\ComplianceController::class, 'updateLegal'])->name('legal.update');
    Route::get('/retention', [Admin\ComplianceController::class, 'retention'])->name('retention');

    // Investigations (need to know: team and owner only; checked in the controller)
    Route::get('/investigations', [Admin\InvestigationController::class, 'index'])->name('investigations');
    Route::post('/investigations', [Admin\InvestigationController::class, 'store'])->name('investigations.store');
    Route::get('/investigations/{investigation}', [Admin\InvestigationController::class, 'show'])->name('investigations.show');
    Route::put('/investigations/{investigation}', [Admin\InvestigationController::class, 'update'])->name('investigations.update');
    Route::post('/investigations/{investigation}/evidence', [Admin\InvestigationController::class, 'storeEvidence'])->middleware('throttle:30,1')->name('investigations.evidence');
    Route::get('/investigations/{investigation}/evidence/{evidence}/download', [Admin\InvestigationController::class, 'download'])->name('investigations.download');
    Route::post('/investigations/{investigation}/evidence/{evidence}/source', [Admin\InvestigationController::class, 'reveal'])->name('investigations.reveal');
    Route::post('/investigations/{investigation}/notes', [Admin\InvestigationController::class, 'storeNote'])->name('investigations.note');

    // Video studio (permissions checked in the controller)
    Route::get('/videos', [Admin\VideoController::class, 'index'])->name('videos');
    Route::post('/videos/chunk', [Admin\VideoController::class, 'chunk'])->middleware('throttle:300,1')->name('videos.chunk');
    Route::get('/videos/{video}', [Admin\VideoController::class, 'show'])->name('videos.show');
    Route::put('/videos/{video}', [Admin\VideoController::class, 'update'])->name('videos.update');
    Route::delete('/videos/{video}', [Admin\VideoController::class, 'destroy'])->name('videos.destroy');
    Route::post('/videos/{video}/approve', [Admin\VideoController::class, 'approve'])->name('videos.approve');
    Route::post('/videos/{video}/retry', [Admin\VideoController::class, 'retry'])->name('videos.retry');
    Route::post('/videos/{video}/withdraw', [Admin\VideoController::class, 'withdraw'])->name('videos.withdraw');
    Route::post('/videos/{video}/captions', [Admin\VideoController::class, 'storeCaption'])->middleware('throttle:30,1')->name('videos.captions.store');
    Route::delete('/videos/{video}/captions/{caption}', [Admin\VideoController::class, 'destroyCaption'])->name('videos.captions.destroy');

    // Data journalism (permissions checked in the controller)
    Route::get('/datasets', [Admin\DatasetController::class, 'index'])->name('datasets');
    Route::post('/datasets', [Admin\DatasetController::class, 'store'])->middleware('throttle:30,1')->name('datasets.store');
    Route::get('/datasets/{dataset}', [Admin\DatasetController::class, 'edit'])->name('datasets.edit');
    Route::put('/datasets/{dataset}', [Admin\DatasetController::class, 'update'])->middleware('throttle:30,1')->name('datasets.update');
    Route::post('/datasets/{dataset}/publish', [Admin\DatasetController::class, 'publish'])->name('datasets.publish');
    Route::post('/datasets/{dataset}/unpublish', [Admin\DatasetController::class, 'unpublish'])->name('datasets.unpublish');
    Route::post('/datasets/{dataset}/charts', [Admin\DatasetController::class, 'storeChart'])->name('datasets.charts.store');
    Route::put('/datasets/{dataset}/charts/{chart}', [Admin\DatasetController::class, 'updateChart'])->name('datasets.charts.update');
    Route::delete('/datasets/{dataset}/charts/{chart}', [Admin\DatasetController::class, 'destroyChart'])->name('datasets.charts.destroy');

    // Front page and breaking news
    Route::get('/front-page', [Admin\FrontPageController::class, 'edit'])->name('frontpage');
    Route::put('/front-page', [Admin\FrontPageController::class, 'update'])->name('frontpage.update');
    Route::get('/breaking', [Admin\FrontPageController::class, 'breaking'])->name('breaking');
    Route::post('/breaking', [Admin\FrontPageController::class, 'storeBreaking'])->name('breaking.store');
    Route::post('/breaking/{alert}/end', [Admin\FrontPageController::class, 'endBreaking'])->name('breaking.end');

    // Media library
    Route::get('/media', [Admin\MediaController::class, 'index'])->name('media');
    Route::post('/media', [Admin\MediaController::class, 'store'])->middleware('throttle:30,1')->name('media.store');
    Route::get('/media/picker', [Admin\MediaController::class, 'picker'])->name('media.picker');
    Route::get('/media/{media}', [Admin\MediaController::class, 'edit'])->name('media.edit');
    Route::get('/media/{media}/staging-preview', [Admin\MediaController::class, 'stagingPreview'])->name('media.staging');
    Route::put('/media/{media}', [Admin\MediaController::class, 'update'])->name('media.update');
    Route::post('/media/{media}/approve', [Admin\MediaController::class, 'approve'])->name('media.approve');
    Route::post('/media/{media}/reject', [Admin\MediaController::class, 'reject'])->name('media.reject');

    // Taxonomy
    Route::get('/taxonomy', [Admin\TaxonomyController::class, 'index'])->name('taxonomy');
    Route::post('/categories', [Admin\TaxonomyController::class, 'storeCategory'])->name('categories.store');
    Route::put('/categories/{category}', [Admin\TaxonomyController::class, 'updateCategory'])->name('categories.update');
    Route::post('/tags', [Admin\TaxonomyController::class, 'storeTag'])->name('tags.store');
    Route::put('/tags/{tag}', [Admin\TaxonomyController::class, 'updateTag'])->name('tags.update');

    // SEO
    Route::get('/seo', [Admin\SeoController::class, 'audit'])->name('seo');
    Route::get('/seo/reports', [Admin\SeoController::class, 'reports'])->name('seo.reports');
    Route::get('/seo/reports/{name}.{format}', [Admin\SeoController::class, 'export'])->where(['name' => '\d{8}-\d{6}-[a-z]+(?:-[a-z]+)*', 'format' => 'json|md|csv'])->name('seo.reports.export');
    Route::post('/seo/reports/run', [Admin\SeoController::class, 'run'])->middleware('throttle:6,1')->name('seo.reports.run');
    Route::get('/redirects', [Admin\RedirectController::class, 'index'])->name('redirects');
    Route::post('/redirects', [Admin\RedirectController::class, 'store'])->name('redirects.store');
    Route::delete('/redirects/{redirect}', [Admin\RedirectController::class, 'destroy'])->name('redirects.destroy');

    // Audience and analytics
    Route::get('/analytics', [Admin\AnalyticsController::class, 'index'])->name('analytics');
    Route::get('/analytics/export', [Admin\AnalyticsController::class, 'export'])->name('analytics.export');
    Route::get('/integrations', [Admin\IntegrationController::class, 'index'])->name('integrations');
    Route::get('/integrations/google/connect', [Admin\IntegrationController::class, 'connect'])->name('integrations.connect');
    Route::get('/integrations/google/callback', [Admin\IntegrationController::class, 'callback'])->name('integrations.callback');
    Route::post('/integrations/{provider}/sync', [Admin\IntegrationController::class, 'sync'])->whereIn('provider', \App\Jobs\SyncGoogleData::PROVIDERS)->name('integrations.sync');
    Route::post('/integrations/google/disconnect', [Admin\IntegrationController::class, 'disconnect'])->name('integrations.disconnect');
    Route::post('/integrations/pagespeed/key', [Admin\IntegrationController::class, 'savePageSpeedKey'])->name('integrations.pagespeed.save');
    Route::post('/integrations/pagespeed/remove', [Admin\IntegrationController::class, 'removePageSpeedKey'])->name('integrations.pagespeed.remove');

    Route::get('/newsletter', [Admin\AudienceController::class, 'newsletter'])->name('newsletter');
    Route::get('/newsletter/export', [Admin\AudienceController::class, 'exportSubscribers'])->name('newsletter.export');
    Route::get('/newsletter/issues', [Admin\NewsletterCampaignController::class, 'index'])->name('newsletter.campaigns');
    Route::get('/newsletter/issues/create', [Admin\NewsletterCampaignController::class, 'create'])->name('newsletter.campaigns.create');
    Route::post('/newsletter/issues', [Admin\NewsletterCampaignController::class, 'store'])->name('newsletter.store');
    Route::get('/newsletter/issues/{campaign}', [Admin\NewsletterCampaignController::class, 'edit'])->name('newsletter.campaign');
    Route::put('/newsletter/issues/{campaign}', [Admin\NewsletterCampaignController::class, 'update'])->name('newsletter.update');
    Route::get('/newsletter/issues/{campaign}/preview', [Admin\NewsletterCampaignController::class, 'preview'])->name('newsletter.preview');
    Route::post('/newsletter/issues/{campaign}/test', [Admin\NewsletterCampaignController::class, 'test'])->middleware('throttle:10,1')->name('newsletter.test');
    Route::post('/newsletter/issues/{campaign}/send', [Admin\NewsletterCampaignController::class, 'send'])->name('newsletter.send');
    Route::post('/newsletter/issues/{campaign}/cancel', [Admin\NewsletterCampaignController::class, 'cancel'])->name('newsletter.cancel');
    Route::get('/comments', [Admin\CommentModerationController::class, 'index'])->name('comments');
    Route::post('/comments/{comment}/moderate', [Admin\CommentModerationController::class, 'moderate'])->name('comments.moderate');
    Route::delete('/comments/{comment}', [Admin\CommentModerationController::class, 'destroy'])->name('comments.destroy');
    Route::post('/comments/{comment}/ban', [Admin\CommentModerationController::class, 'ban'])->name('comments.ban');
    Route::post('/comments/{comment}/reject-network-queue', [Admin\CommentModerationController::class, 'rejectWaitingFromNetwork'])->name('comments.reject_network_queue');
    Route::delete('/comment-bans/{ban}', [Admin\CommentModerationController::class, 'lift'])->name('comments.bans.lift');
    Route::put('/articles/{article}/comments', [Admin\CommentModerationController::class, 'close'])->name('comments.close');
    Route::get('/placements', [Admin\AudienceController::class, 'placements'])->name('placements');
    Route::put('/placements/{key}', [Admin\AudienceController::class, 'updatePlacement'])->whereIn('key', array_keys(\App\Models\AdPlacement::KEYS))->name('placements.update');

    Route::get('/enquiries', [Admin\EnquiryController::class, 'index'])->name('enquiries');
    Route::get('/enquiries/{enquiry}', [Admin\EnquiryController::class, 'show'])->name('enquiries.show');
    Route::put('/enquiries/{enquiry}', [Admin\EnquiryController::class, 'update'])->name('enquiries.update');

    // Staff, settings and audit
    Route::get('/staff', [Admin\StaffController::class, 'index'])->name('staff');
    Route::post('/staff/invitations', [Admin\StaffController::class, 'invite'])->name('staff.invite');
    Route::post('/staff/invitations/{invitation}/revoke', [Admin\StaffController::class, 'revokeInvitation'])->name('staff.invitations.revoke');
    Route::put('/staff/{user}', [Admin\StaffController::class, 'update'])->name('staff.update');
    Route::post('/staff/{user}/grants', [Admin\StaffController::class, 'grant'])->name('staff.grant');
    Route::delete('/staff/{user}/grants/{grant}', [Admin\StaffController::class, 'takeBack'])->whereNumber('grant')->name('staff.grant.delete');
    Route::post('/staff/{user}/sign-out', [Admin\StaffController::class, 'revokeSessions'])->name('staff.revoke');
    Route::post('/staff/{user}/reset-mfa', [Admin\StaffController::class, 'resetMfa'])->middleware(ConfirmPasswordController::MIDDLEWARE)->name('staff.reset-mfa');

    // The automated newsroom (owner and administrators): switch, limits, pause, packages, tokens, unpublishing.
    Route::get('/newsroom-desk', [Admin\NewsroomDeskController::class, 'index'])->name('newsroom-desk.index');
    Route::put('/newsroom-desk/settings', [Admin\NewsroomDeskController::class, 'updateSettings'])->name('newsroom-desk.settings');
    Route::post('/newsroom-desk/resume', [Admin\NewsroomDeskController::class, 'resume'])->name('newsroom-desk.resume');
    Route::post('/newsroom-desk/articles/{article}/unpublish', [Admin\NewsroomDeskController::class, 'unpublish'])->name('newsroom-desk.unpublish');

    // The news engine (owner and administrators): what it does, switches, desks, sources, yes or no to stories. The football
    // engine has the same pages at its own addresses; without it on the server they answer 404.
    foreach (['news-engine', 'football-engine'] as $engine) {
        Route::prefix('/'.$engine)->name($engine.'.')->group(function () {
            Route::get('/', [Admin\NewsEngineController::class, 'index'])->name('index');
            Route::put('/settings', [Admin\NewsEngineController::class, 'updateSettings'])->name('settings');
            Route::get('/ask-all', [Admin\NewsEngineController::class, 'confirmAskAll'])->name('ask-all.confirm');
            Route::put('/ask-all', [Admin\NewsEngineController::class, 'askAll'])->name('ask-all');
            Route::get('/sources', [Admin\NewsEngineController::class, 'sources'])->name('sources');
            Route::post('/sources', [Admin\NewsEngineController::class, 'source'])->name('source');
            Route::get('/cover', [Admin\NewsEngineController::class, 'cover'])->name('cover');
            Route::get('/stories/{event}', [Admin\NewsEngineController::class, 'story'])->where('event', '[0-9]{1,15}')->name('story');
            Route::post('/stories/{event}', [Admin\NewsEngineController::class, 'wish'])->where('event', '[0-9]{1,15}')->name('wish');
        });
    }

    Route::get('/settings', [Admin\SettingsController::class, 'edit'])->name('settings');
    Route::put('/settings', [Admin\SettingsController::class, 'update'])->name('settings.update');
    Route::get('/settings/history/{key}', [Admin\SettingsController::class, 'history'])->where('key', '[a-z_]+\.[a-z_]+')->name('settings.history');

    Route::get('/health', [Admin\HealthController::class, 'index'])->name('health');
    Route::get('/audit', [Admin\AuditController::class, 'index'])->name('audit');
    Route::get('/audit/export', [Admin\AuditController::class, 'export'])->name('audit.export');
});
