<?php

use App\Http\Controllers\Admin\Politics as Newsroom;
use App\Http\Controllers\Politics as Pub;
use Illuminate\Support\Facades\Route;

/*
| Political database: public pages under /politics/data and newsroom pages under
| /admin/politics. Included from routes/web.php BEFORE the /politics/{slug}
| topic route so that /politics/data/... is not captured as a topic slug.
| This file is already inside the 'web' middleware group.
*/

Route::prefix('politics/data')->name('politics.data')->group(function () {
    Route::get('/', [Pub\HubController::class, 'index']);
    Route::get('/countries/{country:slug}', [Pub\CountryController::class, 'show'])->name('.country');
    Route::get('/parties/{slug}', [Pub\PartyController::class, 'show'])->name('.party');
    Route::get('/people/{slug}', [Pub\PersonController::class, 'show'])->name('.person');
    Route::get('/institutions/{slug}', [Pub\InstitutionController::class, 'show'])->name('.institution');
    Route::get('/search', [Pub\DirectoryController::class, 'index'])->middleware('throttle:search')->name('.search');
    Route::get('/legislation', [Pub\LegislationController::class, 'index'])->name('.legislation');
    Route::get('/legislation/{slug}', [Pub\LegislationController::class, 'show'])->name('.bill');
    Route::get('/elections/{slug}', [Pub\ElectionController::class, 'show'])->name('.election');
});

Route::prefix('admin/politics')->name('admin.politics.')->middleware(['auth', 'editorial', 'mfa'])->group(function () {
    Route::get('/', [Newsroom\OverviewController::class, 'index'])->name('index');

    // Only the five known entity types match {type}; anything else (such as "results") falls through.
    $types = implode('|', Newsroom\Entities::TYPES);

    Route::controller(Newsroom\EntityController::class)->where(['type' => $types])->group(function () {
        Route::get('/{type}', 'index')->name('entity.index');
        Route::get('/{type}/create', 'create')->name('entity.create');
        Route::post('/{type}', 'store')->name('entity.store');
        Route::get('/{type}/{id}/edit', 'edit')->whereNumber('id')->name('entity.edit');
        Route::put('/{type}/{id}', 'update')->whereNumber('id')->name('entity.update');
    });

    Route::where(['type' => $types, 'id' => '[0-9]+'])->group(function () {
        Route::post('/{type}/{id}/verify', [Newsroom\WorkflowController::class, 'verify'])->name('entity.verify');
        Route::post('/{type}/{id}/publish', [Newsroom\WorkflowController::class, 'publish'])->name('entity.publish');
        Route::post('/{type}/{id}/unpublish', [Newsroom\WorkflowController::class, 'unpublish'])->name('entity.unpublish');
        Route::post('/{type}/{id}/sources', [Newsroom\SourceController::class, 'store'])->name('entity.sources.store');
        Route::post('/{type}/{id}/articles', [Newsroom\CoverageController::class, 'attach'])->name('entity.articles.attach');
        Route::delete('/{type}/{id}/articles/{article}', [Newsroom\CoverageController::class, 'detach'])->whereNumber('article')->name('entity.articles.detach');
    });

    Route::post('/{type}/{id}/updates', [Newsroom\AccountabilityUpdateController::class, 'store'])
        ->where(['type' => implode('|', Newsroom\Entities::ACCOUNTABILITY), 'id' => '[0-9]+'])->name('entity.updates.store');
    Route::delete('/{type}/{id}/updates/{update}', [Newsroom\AccountabilityUpdateController::class, 'destroy'])
        ->where(['type' => implode('|', Newsroom\Entities::ACCOUNTABILITY), 'id' => '[0-9]+', 'update' => '[0-9]+'])->name('entity.updates.destroy');

    Route::post('/legislation/{id}/events', [Newsroom\LegislationEventController::class, 'store'])->whereNumber('id')->name('events.store');

    Route::post('/elections/{id}/results', [Newsroom\ElectionResultController::class, 'store'])->whereNumber('id')->name('results.store');
    Route::get('/results/{result}/edit', [Newsroom\ElectionResultController::class, 'edit'])->name('results.edit');
    Route::put('/results/{result}', [Newsroom\ElectionResultController::class, 'update'])->name('results.update');
    Route::post('/results/{result}/verify', [Newsroom\ElectionResultController::class, 'verify'])->name('results.verify');
});
