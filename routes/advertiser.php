<?php

use App\Http\Controllers\Advertiser;
use App\Http\Controllers\Auth\ConfirmPasswordController;
use Illuminate\Support\Facades\Route;

/*
| Advertiser portal (owner brief 2026-12-14). People at an advertiser sign in at /login like staff, but their role
| holds no newsroom permission: they reach only these pages, and every page shows only their own company's
| campaigns, adverts, reports, invoices and sponsored-article requests (App\Http\Middleware\AdvertiserAccess).
| Accounts come only from a single-use invitation created by commercial staff in the advertising manager.
*/
Route::middleware('guest')->group(function () {
    Route::get('/advertiser/invitations/{token}', [Advertiser\InvitationController::class, 'show'])
        ->where('token', '[A-Za-z0-9]{40,80}')->name('advertiser.invitations.show');
    Route::post('/advertiser/invitations/{token}', [Advertiser\InvitationController::class, 'accept'])
        ->where('token', '[A-Za-z0-9]{40,80}')->middleware('throttle:login');
});

Route::prefix('advertiser')->name('advertiser.')->middleware(['auth', 'advertiser'])->group(function () {
    Route::get('/', [Advertiser\DashboardController::class, 'index'])->name('dashboard');

    // As for staff (routes/admin.php): replacing the authenticator or renewing recovery codes needs the password typed
    // again within 15 minutes (SEC-M1).
    Route::get('/security', [Advertiser\SecurityController::class, 'show'])->middleware(ConfirmPasswordController::REPLACE_MIDDLEWARE)->name('security');
    Route::post('/security', [Advertiser\SecurityController::class, 'confirm'])->middleware(['throttle:10,1', ConfirmPasswordController::REPLACE_MIDDLEWARE])->name('security.confirm');
    Route::post('/security/recovery-codes', [Advertiser\SecurityController::class, 'regenerate'])->middleware(['throttle:10,1', ConfirmPasswordController::MIDDLEWARE])->name('security.recovery');

    Route::get('/campaigns/create', [Advertiser\CampaignController::class, 'create'])->name('campaigns.create');
    Route::post('/campaigns', [Advertiser\CampaignController::class, 'store'])->middleware('throttle:30,1')->name('campaigns.store');
    Route::get('/campaigns/{campaign}', [Advertiser\CampaignController::class, 'show'])->whereNumber('campaign')->name('campaigns.show');
    Route::put('/campaigns/{campaign}', [Advertiser\CampaignController::class, 'update'])->whereNumber('campaign')->name('campaigns.update');
    Route::post('/campaigns/{campaign}/{action}', [Advertiser\CampaignController::class, 'transition'])->whereNumber('campaign')
        ->whereIn('action', ['submit', 'withdraw', 'pause', 'resume', 'end'])->name('campaigns.transition');
    Route::get('/campaigns/{campaign}/report.csv', [Advertiser\CampaignController::class, 'export'])->whereNumber('campaign')->name('campaigns.export');

    Route::post('/campaigns/{campaign}/adverts', [Advertiser\CreativeController::class, 'store'])->whereNumber('campaign')
        ->middleware('throttle:20,1')->name('creatives.store');
    Route::delete('/adverts/{creative}', [Advertiser\CreativeController::class, 'destroy'])->whereNumber('creative')->name('creatives.destroy');

    Route::get('/invoices', [Advertiser\InvoiceController::class, 'index'])->name('invoices');
    Route::get('/invoices/{invoice}', [Advertiser\InvoiceController::class, 'show'])->whereNumber('invoice')->name('invoices.show');

    Route::get('/sponsored', [Advertiser\SponsoredController::class, 'index'])->name('sponsored');
    Route::post('/sponsored', [Advertiser\SponsoredController::class, 'store'])->middleware('throttle:10,1')->name('sponsored.store');
    Route::post('/sponsored/{sponsored}/withdraw', [Advertiser\SponsoredController::class, 'withdraw'])->whereNumber('sponsored')->name('sponsored.withdraw');
});
