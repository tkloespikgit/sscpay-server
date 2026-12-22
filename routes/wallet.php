<?php

use App\Http\Controllers\CryptoWalletController;
use App\Support\WalletReleaseManifest;
use Illuminate\Support\Facades\Route;

Route::post('pair', CryptoWalletController::class)->middleware('throttle:wallet-pair')->name('wallet.pair');

Route::middleware('throttle:wallet-read')->group(function (): void {
    Route::post('sweeps', CryptoWalletController::class)->name('wallet.sweeps');
    Route::get('bindings', CryptoWalletController::class)->name('wallet.bindings');
    Route::get('updates/{platform}', CryptoWalletController::class)
        ->whereIn('platform', array_keys(WalletReleaseManifest::PLATFORMS))
        ->name('wallet.update-check');
    Route::get('updates/{platform}/{version}/archive', CryptoWalletController::class)
        ->whereIn('platform', array_keys(WalletReleaseManifest::PLATFORMS))
        ->where('version', WalletReleaseManifest::BASE_VERSION)
        ->middleware('throttle:30,1,wallet-update-archive')
        ->name('wallet.update-archive');
    Route::get('addresses', CryptoWalletController::class)->name('wallet.addresses');
    Route::get('addresses/{ref}', CryptoWalletController::class)->where('ref', '[a-f0-9]{64}')->name('wallet.address');
    Route::get('sweep-check/{ref}', CryptoWalletController::class)->where('ref', '[a-f0-9]{64}')->name('wallet.sweep-check');
});
