<?php

use App\Http\Controllers\Store\CalculatorController;
use App\Http\Controllers\Store\CartController;
use App\Http\Controllers\Store\CatalogController;
use App\Http\Controllers\Store\CheckoutController;
use App\Http\Controllers\Store\HomeController;
use App\Http\Controllers\Store\LoginController;
use App\Http\Controllers\Store\MidtransNotificationController;
use App\Http\Controllers\Store\OrderController;
use App\Http\Controllers\Store\OrderPaymentController;
use App\Http\Controllers\Store\PageController;
use App\Http\Controllers\Store\ProfileController;
use App\Http\Controllers\Store\RegisterController;
use App\Http\Middleware\EnsureUserIsBuyer;
use App\Http\Middleware\EnsureUserIsLoggedIn;
use App\Http\Middleware\ExpireOverdueOrders;
use Illuminate\Support\Facades\Route;

Route::middleware(ExpireOverdueOrders::class)->group(function (): void {
    Route::get('/', [HomeController::class, 'index'])->name('home');
    Route::get('/produk', [CatalogController::class, 'index'])->name('catalog.index');
    Route::get('/produk/saran', [CatalogController::class, 'suggest'])->middleware('throttle:60,1')->withoutMiddleware(ExpireOverdueOrders::class)->name('catalog.suggest');
    Route::get('/produk/{slug}', [CatalogController::class, 'show'])->name('catalog.show');
    Route::get('/kalkulator', [CalculatorController::class, 'index'])->name('calculator');
    Route::get('/kontak', [PageController::class, 'contact'])->name('contact');
    Route::get('/privasi', [PageController::class, 'privacy'])->name('privacy');

    Route::middleware('guest')->group(function (): void {
        Route::get('/login', [LoginController::class, 'create'])->name('login');
        Route::post('/login', [LoginController::class, 'store'])->name('login.store');
        Route::get('/register', [RegisterController::class, 'create'])->name('register');
        Route::post('/register', [RegisterController::class, 'store'])->name('register.store');
    });
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
    Route::post('/midtrans/notifikasi', MidtransNotificationController::class)
        ->middleware('throttle:120,1')
        ->withoutMiddleware(ExpireOverdueOrders::class)
        ->name('midtrans.notification');

    Route::middleware([EnsureUserIsLoggedIn::class, EnsureUserIsBuyer::class])->group(function (): void {
        Route::get('/keranjang', [CartController::class, 'index'])->name('cart.index');
        Route::post('/keranjang', [CartController::class, 'store'])->name('cart.store');
        Route::patch('/keranjang/{id}', [CartController::class, 'update'])->name('cart.update');
        Route::delete('/keranjang/{id}', [CartController::class, 'destroy'])->name('cart.destroy');

        Route::get('/checkout', [CheckoutController::class, 'index'])->name('checkout.index');
        Route::post('/checkout', [CheckoutController::class, 'store'])->name('checkout.store');
        Route::post('/checkout/langsung', [CheckoutController::class, 'direct'])->name('checkout.direct');

        Route::controller(OrderPaymentController::class)->prefix('/pesanan/{order:order_number}')->scopeBindings()->group(function (): void {
            Route::get('/bayar', 'create')->name('orders.payment.create')->can('manage', 'order');
            Route::post('/bayar', 'store')->name('orders.payment.store')->can('manage', 'order');
            Route::post('/bayar/midtrans', 'gateway')->middleware('throttle:20,1')->name('orders.payment.gateway')->can('manage', 'order');
            Route::get('/bayar/selesai', 'finish')->name('orders.payment.finish')->can('view', 'order');
            Route::get('/bukti/{payment}', 'showProof')->name('orders.payment.proof')->can('view', 'order');
        });

        Route::controller(ProfileController::class)->prefix('/akun/profil')->name('account.profile.')->group(function (): void {
            Route::get('/', 'edit')->name('edit');
            Route::put('/', 'update')->name('update');
            Route::put('/kata-sandi', 'updatePassword')->name('password')->middleware('throttle:10,1');
            Route::post('/alamat', 'storeAddress')->name('addresses.store')->middleware('throttle:20,1');
            Route::patch('/alamat/{id}/utama', 'makeDefaultAddress')->name('addresses.default')->whereNumber('id');
            Route::delete('/alamat/{id}', 'destroyAddress')->name('addresses.destroy')->whereNumber('id');
        });

        Route::controller(OrderController::class)->prefix('/akun/pesanan')->name('account.orders.')->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('/{order:order_number}', 'show')->name('show')->can('view', 'order');
            Route::post('/{order:order_number}/batalkan', 'cancel')->name('cancel')->can('manage', 'order');
            Route::post('/{order:order_number}/terima', 'confirmReceived')->name('receive')->can('manage', 'order');
            Route::post('/{order:order_number}/pesan-ulang', 'reorder')->name('reorder')->can('manage', 'order');
        });
    });
});
