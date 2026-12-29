<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Http\Middleware\LogVisitor;
use App\Http\Middleware\RoleMiddleware;
use App\Http\Middleware\OfficeOnly; // Pastikan ini di-import

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        // API Integrasi untuk aplikasi lain: stateless (tanpa sesi/CSRF), kunci klien API.
        then: function () {
            \Illuminate\Support\Facades\Route::middleware('api')->group(base_path('routes/api_v1.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        
        // 0. RADAR KEAMANAN TINGKAT TINGGI (HTTP REQUEST SMUGGLING, STREAM DoS, INJEKSI HEADER)
        $middleware->prepend(\App\Http\Middleware\SecurityFirewallMiddleware::class);

        // Pengalihan cerdas tamu belum login: pertahankan URL tujuan di query 'redirect'
        $middleware->redirectGuestsTo(fn (\Illuminate\Http\Request $request) => route('login', ['redirect' => $request->fullUrl()]));

        // 1. SOLUSI UTAMA TUNNELING & SSL
        // Menjaga agar aset (CSS/JS) tetap HTTPS meski di balik Cloudflare/Proxy
        $middleware->trustProxies(at: '*');

        // =====================================================================
        // SULTAN CONFIG: KECUALIKAN GERBANG MASUK FILE FISIK PESS DARI CSRF
        // =====================================================================
        $middleware->validateCsrfTokens(except: [
            'api/v1/pess/receive-submission',
            'login',
            'api/login',
            'api/mobile/*',
            'api/mobile/login',
            'api/mobile/config'
        ]);

        // 2. REGISTRASI SELURUH ALIAS MIDDLEWARE (Disatukan di sini)
        $middleware->alias([
            'role'        => RoleMiddleware::class,
            'office.only' => OfficeOnly::class, // Pagar Radar IP Kantor
            // Otorisasi web dengan aturan yang sama seperti API mobile (audit 2026-11)
            'perm'        => \App\Http\Middleware\PermissionMiddleware::class,
            // Autentikasi token Sanctum + permission untuk seluruh /api/mobile/*
            'mobile.auth' => \App\Http\Middleware\MobileApiAuth::class,
            // Kunci klien API + scope untuk /api/v1/* (API Integrasi aplikasi lain)
            'api.client'  => \App\Http\Middleware\ApiClientAuth::class,
            // Halaman pemohon tanpa login: ditutup/dialihkan setelah ADMINTEL dipakai
            'pemohon.lama' => \App\Http\Middleware\HalamanPemohonLama::class,
        ]);

        // 3. KONFIGURASI STACK MIDDLEWARE WEB
        // Sinyal realtime (Reverb) dikirim setelah respons, untuk semua rute.
        $middleware->append(\App\Http\Middleware\FlushRealtime::class);

        $middleware->web(append: [
            // Sesi akun ber-MFA tanpa OTP terverifikasi dikeluarkan (audit K04).
            \App\Http\Middleware\CheckMFA::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
            
            /** * LogVisitor: Mencatat aktivitas Nama & NRP personel.
             * Diletakkan di stack WEB agar bisa membaca session login.
             */
            LogVisitor::class,

            // Catat perangkat/sesi web yang sedang dipakai (halaman Perangkat & sesi).
            \App\Http\Middleware\TrackDeviceSession::class,

            // Jejak aksi pengguna terhadap data (Log Aktivitas, khusus admin). Login tidak dicatat di sini.
            \App\Http\Middleware\RecordActivity::class,
        ]);

    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // 403 untuk personel yang login tampil sebagai SweetAlert, bukan halaman error bawaan. Status tetap 403;
        // API, gambar, dan bingkai (iframe) tidak diubah.
        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\HttpException $e, \Illuminate\Http\Request $request) {
            if ($e->getStatusCode() !== 403 || $request->is('api/*') || !$request->user()) {
                return null;
            }
            $pesan = in_array($e->getMessage(), ['', 'This action is unauthorized.'], true) ? 'Anda tidak memiliki akses ke halaman atau tindakan ini.' : $e->getMessage();
            if ($request->header('X-Inertia')) {
                return response()->json(['message' => $pesan], 403); // ditangkap router.on('invalid') di app.js
            }
            if (!str_contains((string) $request->header('Accept'), 'text/html') || $request->header('Sec-Fetch-Dest') === 'iframe') {
                return null;
            }

            // rescue: bila halamannya gagal dibuat (mis. aset belum di-build), tetap 403 bawaan, bukan 500.
            return rescue(fn () => \Inertia\Inertia::render('AksesDitolak', ['pesan' => $pesan])->toResponse($request)->setStatusCode(403));
        });
    })->create();