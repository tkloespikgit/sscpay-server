<?php

use App\Http\Controllers\CryptoWalletController;
use Illuminate\Support\Facades\Route;

Route::post('pair', CryptoWalletController::class)->middleware('throttle:wallet-pair')->name('wallet.pair');

Route::middleware('throttle:wallet-read')->group(function (): void {
    Route::get('bindings', CryptoWalletController::class)->name('wallet.bindings');
    Route::get('addresses', CryptoWalletController::class)->name('wallet.addresses');
    Route::get('addresses/{ref}', CryptoWalletController::class)->where('ref', '[a-f0-9]{64}')->name('wallet.address');
    Route::get('sweep-check/{ref}', CryptoWalletController::class)->where('ref', '[a-f0-9]{64}')->name('wallet.sweep-check');
});
