<?php

use App\Http\Controllers\AdminReportController;
use App\Http\Controllers\AdminSettingsController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\CounterSaleController;
use App\Http\Controllers\CustomerDashboardController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\PasswordController;
use App\Http\Controllers\PaymentWebhookController;
use App\Http\Controllers\PublicController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\SuperAdminController;
use App\Http\Controllers\SuperAdminManagementController;
use App\Http\Controllers\VerificationController;
use Illuminate\Support\Facades\Route;

Route::get('/assets/jembergo-logo.png', fn () => response()->file(resource_path('images/logo.png')))->name('assets.logo.raster');
Route::get('/assets/jembergo-logo.svg', fn () => response()->file(resource_path('images/logo.svg'), ['Content-Type' => 'image/svg+xml']))->name('assets.logo');
Route::get('/assets/jembergo-hero.png', fn () => response()->file(resource_path('images/bg.png')))->name('assets.hero1');
Route::get('/assets/jembergo-hero-2.png', fn () => response()->file(resource_path('images/hero2.png')))->name('assets.hero2');
Route::get('/assets/jembergo-hero-3.png', fn () => response()->file(resource_path('images/hero3.png')))->name('assets.hero3');
Route::get('/assets/jembergo-hero-4.png', fn () => response()->file(resource_path('images/hero4.png')))->name('assets.hero4');
Route::get('/assets/jembergo-hero-5.png', fn () => response()->file(resource_path('images/hero6.png')))->name('assets.hero5');
Route::get('/assets/jembergo-background.png', fn () => response()->file(resource_path('images/bg.png')))->name('assets.background');
Route::get('/assets/jembergo-login.png', fn () => response()->file(resource_path('images/login.png')))->name('assets.login');
Route::get('/unduh-apk', function () {
    $apkPath = public_path('downloads/jembergo.apk');

    abort_unless(is_file($apkPath) && is_readable($apkPath), 404);

    return response()->download($apkPath, 'jembergo.apk', [
        'Content-Type' => 'application/vnd.android.package-archive',
    ]);
})->name('apk.download');

// Halaman yang dapat dibuka tanpa akun: informasi wisata, destinasi, dan artikel.
Route::get('/', [PublicController::class, 'home'])->name('home');
Route::get('/tentang', [PublicController::class, 'about'])->name('about');
Route::view('/kebijakan-privasi', 'public.privacy-policy')->name('privacy-policy');
Route::view('/persyaratan-layanan', 'public.terms-of-service')->name('terms-of-service');
Route::get('/destinasi', [PublicController::class, 'destinations'])->name('destinations.index');
Route::get('/destinasi/cari', [PublicController::class, 'destinations'])->name('destinations.search');
Route::get('/destinasi/{id}', [PublicController::class, 'destination'])->whereNumber('id')->name('destinations.show');
Route::get('/artikel', [PublicController::class, 'articles'])->name('articles.index');
Route::get('/artikel/{id}', [PublicController::class, 'article'])->whereNumber('id')->name('articles.show');
Route::get('/tiket/scan', [VerificationController::class, 'ticketScan'])->name('ticket.scan');
Route::post('/payment/midtrans/notification', [PaymentWebhookController::class, 'handle'])->name('payment.midtrans.notification');
Route::post('/api/midtrans/notification', [PaymentWebhookController::class, 'handle'])->name('api.midtrans.notification');
Route::get('/api/tickets/scan', [VerificationController::class, 'ticketData'])->name('api.tickets.scan');

// Autentikasi pengunjung, customer, dan admin; pendaftaran customer memakai OTP email.
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.store');
    Route::get('/auth/google', [AuthController::class, 'redirectToGoogle'])->name('google.redirect');
    Route::get('/auth/google/callback', [AuthController::class, 'handleGoogleCallback'])->middleware('throttle:5,10')->name('google.callback');
    Route::get('/register', [AuthController::class, 'showRegistration'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:20,1')->name('register.store');
    Route::post('/register/verify', [AuthController::class, 'verifyRegistrationOtp'])->middleware('throttle:20,1')->name('register.otp.verify');
    Route::post('/register/resend', [AuthController::class, 'resendRegistrationOtp'])->middleware('throttle:20,1')->name('register.otp.resend');
    Route::get('/forgot-password', [PasswordController::class, 'forgot'])->name('password.request');
    Route::post('/forgot-password', [PasswordController::class, 'sendResetLink'])->middleware('throttle:20,1')->name('password.email');
    Route::post('/forgot-password/verify', [PasswordController::class, 'verifyResetCode'])->middleware('throttle:20,1')->name('password.otp.verify');
    Route::post('/reset-password', [PasswordController::class, 'reset'])->name('password.update');
});

// Dashboard bersama untuk admin destinasi dan superadmin.
Route::middleware('role:SUPER_ADMIN,ADMIN_PARIWISATA')->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
});

Route::middleware('role:SUPER_ADMIN,ADMIN_PARIWISATA,CUSTOMER')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
});

// Pemesanan, pembayaran, tiket, profil, dan ulasan hanya untuk customer.
Route::middleware('role:CUSTOMER')->prefix('customer')->name('customer.')->group(function () {
    Route::get('/pesanan', [CustomerDashboardController::class, 'orders'])->name('orders');
    Route::get('/tiket-saya', [CustomerDashboardController::class, 'activeTickets'])->name('tickets');
    Route::get('/riwayat-tiket', [CustomerDashboardController::class, 'ticketHistory'])->name('ticket-history');
    Route::get('/profil', [CustomerDashboardController::class, 'profile'])->name('profile');
    Route::put('/profil', [CustomerDashboardController::class, 'updateProfile'])->name('profile.update');
    Route::get('/pemesanan/{id}/buat', [BookingController::class, 'create'])->whereNumber('id')->name('booking.create');
    Route::get('/destinasi/{id}/kuota', [BookingController::class, 'quotaAvailability'])->whereNumber('id')->name('booking.quota');
    Route::post('/pemesanan/{id}', [BookingController::class, 'store'])->whereNumber('id')->name('booking.store');
    Route::get('/pemesanan/{id}/checkout', [BookingController::class, 'checkout'])->whereNumber('id')->name('checkout');
    Route::post('/pemesanan/{id}/batal', [BookingController::class, 'cancel'])->whereNumber('id')->name('booking.cancel');
    Route::post('/pemesanan/{id}/bayar', [BookingController::class, 'pay'])->whereNumber('id')->name('payment');
    Route::get('/pemesanan/{id}/qris', [BookingController::class, 'qrisPayment'])->whereNumber('id')->name('qris');
    Route::get('/pemesanan/{id}/qris/image', [BookingController::class, 'qrisImage'])->whereNumber('id')->name('qris.image');
    Route::post('/pemesanan/{id}/reschedule', [BookingController::class, 'reschedule'])->whereNumber('id')->name('reschedule');
    Route::post('/pemesanan/{id}/anggota', [BookingController::class, 'addMembers'])->whereNumber('id')->name('members.add');
    Route::get('/pemesanan/{id}/kelola', [BookingController::class, 'manage'])->whereNumber('id')->name('manage');
    Route::post('/pemesanan/{id}/kelola/review', [BookingController::class, 'reviewChanges'])->whereNumber('id')->name('manage.review');
    Route::get('/pemesanan/{id}/perubahan/{change}/bayar', [BookingController::class, 'additionalCheckout'])->whereNumber('id')->whereNumber('change')->name('change.checkout');
    Route::post('/pemesanan/{id}/perubahan/{change}/bayar', [BookingController::class, 'payAdditional'])->whereNumber('id')->whereNumber('change')->name('change.payment');
    Route::get('/pemesanan/{id}/perubahan/{change}/qris', [BookingController::class, 'additionalQrisPayment'])->whereNumber('id')->whereNumber('change')->name('change.qris');
    Route::get('/pemesanan/{id}/perubahan/{change}/qris/image', [BookingController::class, 'additionalQrisImage'])->whereNumber('id')->whereNumber('change')->name('change.qris.image');
    Route::get('/pemesanan/{id}/e-ticket', [BookingController::class, 'ticket'])->whereNumber('id')->name('ticket');
    Route::get('/pemesanan/{id}/e-ticket/pdf', [BookingController::class, 'ticketPdf'])->whereNumber('id')->name('ticket.pdf');
    Route::get('/tiket/{id}/review', [ReviewController::class, 'create'])->whereNumber('id')->name('review.create');
    Route::post('/tiket/{id}/review', [ReviewController::class, 'store'])->whereNumber('id')->name('review.store');
});

// Rute lama yang tetap diarahkan ke halaman dashboard/profil customer.
Route::middleware('role:CUSTOMER')->group(function () {
    Route::get('/customer/dashboard', [CustomerDashboardController::class, 'orders'])->name('customer.dashboard');
    Route::get('/customer/profil/edit', [CustomerDashboardController::class, 'profile'])->name('profile.edit');
});

// Operasional satu destinasi: loket, verifikasi tiket, kuota, dan laporan.
Route::middleware('role:ADMIN_PARIWISATA')->prefix('admin')->name('admin.')->group(function () {
    Route::get('/pengaturan', [AdminSettingsController::class, 'index'])->name('settings');
    Route::put('/pengaturan/password', [AdminSettingsController::class, 'updatePassword'])->name('settings.password');
    Route::get('/penjualan-loket', [CounterSaleController::class, 'create'])->name('counter-sales.create');
    Route::post('/penjualan-loket', [CounterSaleController::class, 'store'])->name('counter-sales.store');
    Route::get('/penjualan-loket/{id}', [CounterSaleController::class, 'show'])->whereNumber('id')->name('counter-sales.show');
    Route::get('/penjualan-loket/{id}/qris', [CounterSaleController::class, 'qrisPayment'])->whereNumber('id')->name('counter-sales.qris');
    Route::get('/penjualan-loket/{id}/qris/image', [CounterSaleController::class, 'qrisImage'])->whereNumber('id')->name('counter-sales.qris.image');
    Route::get('/verifikasi-tiket', [VerificationController::class, 'index'])->name('verification');
    Route::post('/verifikasi-tiket', [VerificationController::class, 'lookup'])->name('verification.lookup');
    Route::post('/verifikasi-tiket/konfirmasi', [VerificationController::class, 'verify'])->name('verification.verify');
    Route::get('/verifikasi-tiket/{id}/struk', [VerificationController::class, 'receipt'])->whereNumber('id')->name('verification.receipt');
    Route::get('/pemesanan-destinasi', [VerificationController::class, 'bookings'])->name('bookings');
    Route::get('/laporan', [AdminReportController::class, 'index'])->name('report');
    Route::get('/laporan/export', [AdminReportController::class, 'export'])->name('report.export');
    Route::get('/laporan/preview', [AdminReportController::class, 'preview'])->name('report.preview');
    Route::get('/laporan/pdf', [AdminReportController::class, 'pdf'])->name('report.pdf');
    Route::put('/pengaturan-kuota', [DashboardController::class, 'updateQuota'])->name('quota.update');
});

// Pengelolaan seluruh destinasi, akun admin, artikel, dan laporan aplikasi.
Route::middleware('role:SUPER_ADMIN')->prefix('superadmin')->name('superadmin.')->group(function () {
    Route::get('/destinasi', [SuperAdminController::class, 'destinations'])->name('destinations');
    Route::get('/destinasi/arsip', [SuperAdminController::class, 'archivedDestinations'])->name('destinations.archived');
    Route::post('/destinasi', [SuperAdminController::class, 'storeDestination'])->name('destinations.store');
    Route::put('/destinasi/{id}', [SuperAdminController::class, 'updateDestination'])->whereNumber('id')->name('destinations.update');
    Route::delete('/destinasi/{id}', [SuperAdminController::class, 'destroyDestination'])->whereNumber('id')->name('destinations.destroy');
    Route::post('/destinasi/{id}/restore', [SuperAdminController::class, 'restoreDestination'])->whereNumber('id')->name('destinations.restore');
    Route::delete(
        '/destinasi/{destination}/jenis-tiket/{ticket}',
        [SuperAdminController::class, 'destroyTicketType']
    )
        ->whereNumber('destination')
        ->whereNumber('ticket')
        ->name('destinations.ticket-types.destroy');
    Route::delete(
        '/destinasi/{destination}/galeri/{gallery}',
        [SuperAdminController::class, 'destroyGallery']
    )
        ->whereNumber('destination')
        ->whereNumber('gallery')
        ->name('destinations.galleries.destroy');
    Route::get('/laporan', [SuperAdminController::class, 'report'])->name('report');
    Route::get('/laporan/export', [SuperAdminManagementController::class, 'export'])->name('report.export');
    Route::get('/laporan/preview', [SuperAdminManagementController::class, 'reportPreview'])->name('report.preview');
    Route::get('/laporan/pdf', [SuperAdminManagementController::class, 'reportPdf'])->name('report.pdf');
    Route::get('/management', [SuperAdminManagementController::class, 'index'])->name('management');
    Route::get('/management/admin/buat', [SuperAdminManagementController::class, 'createAdmin'])->name('management.admin.create');
    Route::get('/management/admin', [SuperAdminManagementController::class, 'admins'])->name('management.admins');
    Route::get('/management/customer', [SuperAdminManagementController::class, 'customers'])->name('management.customers');
    Route::get('/artikel/tulis', [SuperAdminManagementController::class, 'createArticle'])->name('articles.create');
    Route::get('/artikel', [SuperAdminManagementController::class, 'articles'])->name('articles');
    Route::get('/artikel/{id}/edit', [SuperAdminManagementController::class, 'editArticle'])->whereNumber('id')->name('articles.edit');
    Route::put('/artikel/{id}', [SuperAdminManagementController::class, 'updateArticle'])->whereNumber('id')->name('articles.update');
    Route::post('/management/fasilitas', [SuperAdminManagementController::class, 'facility'])->name('management.facility');
    Route::post('/management/galeri', [SuperAdminManagementController::class, 'gallery'])->name('management.gallery');
    Route::delete('/management/fasilitas/{id}', [SuperAdminManagementController::class, 'destroyFacility'])->whereNumber('id')->name('management.facility.destroy');
    Route::delete('/management/galeri/{id}', [SuperAdminManagementController::class, 'destroyGallery'])->whereNumber('id')->name('management.gallery.destroy');
    Route::post('/artikel', [SuperAdminManagementController::class, 'article'])->name('articles.store');
    Route::delete('/artikel/{id}', [SuperAdminManagementController::class, 'destroyArticle'])->whereNumber('id')->name('articles.destroy');
    Route::post('/management/admin', [SuperAdminManagementController::class, 'admin'])->name('management.admin');
    Route::delete('/management/admin/{id}', [SuperAdminManagementController::class, 'destroyAdmin'])->whereNumber('id')->name('management.admin.destroy');
});
