<?php

use App\Http\GuestController;
use Illuminate\Support\Facades\Route;

Route::controller(GuestController::class)->group(function () {
    Route::get('/bag', 'bag')->name('bag');
    Route::get('/checkout', 'checkout')->name('checkout');
    Route::post('/checkout/check', 'check')->name('check');
    Route::post('/checkout/quote', 'quote')->name('quote');
    Route::post('/checkout', 'place')->name('place');
    Route::get('/receipt', 'checkout')->name('receipt');
    Route::post('/checkout/next', 'restart')->name('restart');
    Route::get('/order', 'entry')->name('entry');
    Route::post('/order', 'redeem')->name('redeem');
    Route::get('/order/status', 'status')->name('status');
});
