<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ContentController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\TourismAdminController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\ReviewController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    // Data publik yang dipakai aplikasi mobile, tanpa token login.
    Route::get('/media/{path}', [ContentController::class, 'publicImage'])
        ->where('path', '.*')
        ->name('media.show');
    Route::get('/destinasi', [ContentController::class, 'destinations'])->name('destinations.index');
    Route::get('/destinasi/{id}', [ContentController::class, 'destination'])->whereNumber('id')->name('destinations.show');
    Route::get('/artikel', [ContentController::class, 'articles'])->name('articles.index');
    Route::get('/artikel/{id}', [ContentController::class, 'article'])->whereNumber('id')->name('articles.show');

    // Login, pendaftaran, verifikasi OTP, dan reset password untuk API mobile.
    Route::get('/auth/google/config', [AuthController::class, 'googleConfig'])->name('auth.google.config');
    Route::post('/auth/google', [AuthController::class, 'googleLogin'])->middleware('throttle:10,1')->name('auth.google');
    Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:20,1')->name('auth.register');
    Route::post('/auth/register/verify', [AuthController::class, 'verifyRegistration'])->middleware('throttle:20,1')->name('auth.register.verify');
    Route::post('/auth/google/verify', [AuthController::class, 'verifyGoogle'])->middleware('throttle:20,1')->name('auth.google.verify');
    Route::post('/auth/otp/resend', [AuthController::class, 'resendOtp'])->middleware('throttle:10,1')->name('auth.otp.resend');
    Route::post('/auth/password/otp', [AuthController::class, 'requestPasswordResetOtp'])->middleware('throttle:20,1')->name('auth.password.otp');
    Route::post('/auth/password/otp/verify', [AuthController::class, 'verifyPasswordResetOtp'])->middleware('throttle:20,1')->name('auth.password.otp.verify');
    Route::post('/auth/password/reset', [AuthController::class, 'resetPassword'])->middleware('throttle:20,1')->name('auth.password.reset');
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:20,1')->name('auth.login');

    Route::middleware(['auth:sanctum', 'api.role:CUSTOMER'])->prefix('customer')->name('customer.')->group(function (): void {
        // Endpoint customer memerlukan token Sanctum berperan CUSTOMER.
        Route::get('/me', [AuthController::class, 'me'])->name('me');
        Route::delete('/auth/token', [AuthController::class, 'logout'])->name('auth.logout');
        Route::get('/profil', [CustomerController::class, 'profile'])->name('profile.show');
        Route::put('/profil', [CustomerController::class, 'updateProfile'])->name('profile.update');
        Route::get('/pesanan', [CustomerController::class, 'orders'])->name('orders.index');
        Route::get('/pesanan/{id}', [CustomerController::class, 'booking'])->whereNumber('id')->name('orders.show');
        Route::post('/pesanan/{id}/batal', [BookingController::class, 'cancel'])->whereNumber('id')->name('orders.cancel');
        Route::get('/pesanan/{id}/e-ticket/pdf', [BookingController::class, 'ticketPdf'])->whereNumber('id')->name('orders.ticket-pdf');
        Route::get('/pesanan/{id}/kelola', [BookingController::class, 'apiManage'])->whereNumber('id')->name('orders.manage');
        Route::post('/pesanan/{id}/kelola', [BookingController::class, 'reviewChanges'])->whereNumber('id')->name('orders.manage.review');
        Route::post('/pesanan/{id}/perubahan/{change}/pembayaran', [BookingController::class, 'payAdditional'])->whereNumber('id')->whereNumber('change')->name('change-payments.store');
        Route::get('/pesanan/{id}/perubahan/{change}/pembayaran', [BookingController::class, 'additionalQrisPayment'])->whereNumber('id')->whereNumber('change')->name('change-payments.show');
        Route::get('/pesanan/{id}/perubahan/{change}/pembayaran/qr-image', [BookingController::class, 'apiAdditionalQrisImage'])->whereNumber('id')->whereNumber('change')->name('change-payments.qr-image');
        Route::get('/destinasi/{id}/kuota', [BookingController::class, 'quotaAvailability'])->whereNumber('id')->name('destinations.quota');
        Route::post('/destinasi/{id}/pemesanan', [BookingController::class, 'store'])->whereNumber('id')->name('orders.store');
        Route::post('/pesanan/{id}/pembayaran', [BookingController::class, 'pay'])->whereNumber('id')->name('payments.store');
        Route::get('/pesanan/{id}/pembayaran/qr-image', [BookingController::class, 'apiQrisImage'])->whereNumber('id')->name('payments.qr-image');
        Route::get('/pesanan/{id}/pembayaran', [BookingController::class, 'checkout'])->whereNumber('id')->name('payments.show');
        Route::post('/tiket/{id}/ulasan', [ReviewController::class, 'store'])->whereNumber('id')->name('reviews.store');
    });

    Route::middleware(['auth:sanctum', 'api.role:ADMIN_PARIWISATA'])->prefix('admin')->name('admin.')->group(function (): void {
        // Endpoint operasional admin dibatasi ke destinasi yang ditugaskan.
        Route::get('/me', [AuthController::class, 'me'])->name('me');
        Route::delete('/auth/token', [AuthController::class, 'logout'])->name('auth.logout');
        Route::get('/dashboard', [TourismAdminController::class, 'dashboard'])->name('dashboard');
        Route::get('/pemesanan', [TourismAdminController::class, 'bookings'])->name('orders.index');
        Route::put('/kuota', [TourismAdminController::class, 'updateQuota'])->name('quota.update');
        Route::post('/verifikasi-tiket', [TourismAdminController::class, 'verifyTicket'])->name('tickets.verify');
    });
});
