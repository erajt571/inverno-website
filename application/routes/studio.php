<?php

use App\Http\AccessController;
use App\Http\CatalogueController;
use App\Http\CommerceController;
use App\Http\EnrolController;
use App\Http\OwnerOnly;
use App\Http\PhotoController;
use App\Http\SiteController;
use App\Http\Storefront;
use App\Http\StudioRequest;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Middleware;

Route::middleware([StudioRequest::class, Middleware::class])->group(function (): void {
    Route::get('/enrol', fn () => Inertia::render('Enrol'))->name('enrol.page');
    Route::post('/enrol/options', [EnrolController::class, 'options'])->name('enrol.options');
    Route::post('/enrol', [EnrolController::class, 'finish'])->name('enrol.finish');
    Route::get('/sign-in', fn () => Inertia::render('Session', ['authenticated' => false]))->name('sign-in');
    Route::middleware('throttle:10,1')->group(function (): void {
        Route::post('/assertion/options', [AccessController::class, 'options'])->name('assertion.options');
        Route::post('/assertion', [AccessController::class, 'login'])->name('assertion.login');
    });
    Route::middleware(OwnerOnly::class)->group(function (): void {
        Route::get('/{screen?}/{id?}', fn () => Inertia::render('Commerce'))
            ->whereIn('screen', ['home', 'orders', 'order', 'edit', 'stock', 'item', 'payments', 'deliveries', 'cases', 'settlements', 'offers', 'insights', 'settings'])->whereNumber('id');
        Route::post('/desk/{task}', [CommerceController::class, 'handle'])
            ->whereIn('task', ['read', 'preview', 'batch', 'check', 'change', 'count', 'quote', 'pending', 'direct', 'settle', 'offer', 'sample', 'compatibility', 'export', 'alert', 'settings', 'rates', 'policy'])->middleware('throttle:120,1,desk');
        Route::get('/session', fn () => Inertia::render('Session', ['authenticated' => true]));
        Route::get('/preview/{id}/card', [Storefront::class, 'previewCard'])->whereNumber('id');
        Route::get('/preview/{id}', [Storefront::class, 'preview'])->whereNumber('id');
        Route::get('/edition/{file}', [Storefront::class, 'asset']);
        Route::get('/content', [SiteController::class, 'index']);
        Route::get('/films', [SiteController::class, 'progress']);
        Route::prefix('content-preview/{version}')->where(['version' => '[1-9][0-9]{0,14}'])->name('studio.site.')->group(function (): void {
            Route::get('/', [Storefront::class, 'listing'])->name('home');
            Route::get('/shop', [Storefront::class, 'listing'])->name('listing');
            Route::get('/sale', [Storefront::class, 'listing'])->name('sale');
            Route::get('/collections/{collection?}', [Storefront::class, 'listing'])->name('collections');
            Route::get('/edits/{key}', [Storefront::class, 'listing'])->name('edit');
            Route::get('/products/{slug}', [Storefront::class, 'product'])->name('product');
            Route::get('/care/{topic}', [Storefront::class, 'service'])->name('care');
        });
        Route::post('/content', [SiteController::class, 'change'])->middleware('throttle:40,1,content');
        Route::post('/films', [SiteController::class, 'upload'])->name('studio.film.upload')->middleware('throttle:4,1,film');
        Route::post('/films/rights', [SiteController::class, 'rights'])->middleware('throttle:20,1,rights');
        Route::post('/films/retry', [SiteController::class, 'retry'])->middleware('throttle:4,1,film');
        Route::get('/clips/{digest}.mp4', [SiteController::class, 'clip'])->name('studio.clip');
        Route::get('/website/{id?}', [CatalogueController::class, 'index'])->whereNumber('id');
        Route::post('/website', [CatalogueController::class, 'change']);
        Route::post('/worksheet', [CatalogueController::class, 'worksheet']);
        Route::post('/library', [CatalogueController::class, 'library'])->middleware('throttle:20,1');
        Route::post('/photos', [CatalogueController::class, 'upload'])->name('studio.upload')->middleware('throttle:20,1');
        Route::get('/photos/{asset}/{file}', PhotoController::class)->name('studio.photo');
        Route::post('/logout', [AccessController::class, 'logout']);
    });
    Route::post('/desk/business', [CommerceController::class, 'business'])->middleware([OwnerOnly::class.':fresh', 'throttle:6,1,business']);
    Route::post('/desk/link', [CommerceController::class, 'link'])->middleware([OwnerOnly::class.':fresh', 'throttle:6,1,link']);
    Route::middleware([OwnerOnly::class.':fresh', 'throttle:6,1'])->group(function (): void {

        Route::post('/backup/options', [AccessController::class, 'backupOptions']);
        Route::post('/backup', [AccessController::class, 'backup']);
        Route::post('/revoke-others', [AccessController::class, 'recover']);
    });
});
