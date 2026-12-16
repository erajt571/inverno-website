<?php

use App\Http\PhotoController;
use App\Http\SiteController;
use App\Http\Storefront;
use Illuminate\Support\Facades\Route;

Route::get('/', [Storefront::class, 'listing'])->name('home');
Route::get('/shop', [Storefront::class, 'listing'])->name('listing');
Route::get('/sale', [Storefront::class, 'listing'])->name('sale');
Route::get('/collections/{collection?}', [Storefront::class, 'listing'])->name('collections');
Route::get('/edits/{key}', [Storefront::class, 'listing'])->where('key', '[0-9a-f]{16}')->name('edit');
Route::get('/products/{slug}', [Storefront::class, 'product'])->name('product');
Route::get('/clips/{digest}.mp4', [SiteController::class, 'clip'])->name('asset.clip');
Route::get('/photos/{asset}/{file}', PhotoController::class)->name('asset.photo');
Route::get('/edition/{file}', [Storefront::class, 'asset'])->name('asset.edition');
Route::get('/care/{topic}', [Storefront::class, 'service'])->name('care');
Route::get('/sitemap.xml', [Storefront::class, 'sitemap'])->name('sitemap');
