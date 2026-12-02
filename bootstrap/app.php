<?php

use App\Http\Middleware\EnsureApiRole;
use App\Http\Middleware\RoleMiddleware;
use App\Models\Pemesanan;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        // Pisahkan halaman web, REST API, dan perintah terjadwal ke file masing-masing.
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Midtrans mengirim callback server-ke-server, jadi pengecualian CSRF hanya untuk webhook ini.
        $middleware->validateCsrfTokens(except: ['payment/midtrans/notification', 'api/midtrans/notification']);
        // Alias ini dipakai routes untuk membatasi akses berdasarkan peran pengguna.
        $middleware->alias([
            'role' => RoleMiddleware::class,
            'api.role' => EnsureApiRole::class,
        ]);
    })
    ->withSchedule(function (Schedule $schedule): void {
        // Tiap menit rapikan pembayaran kedaluwarsa dan tiket yang masa kunjungannya lewat.
        $schedule->call(function (): void {
            Pemesanan::expirePendingPayments();
            Pemesanan::expireTicketsPastVisitDate();
        })->everyMinute();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // API dan permintaan JSON menerima error dalam format JSON, bukan halaman HTML.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
