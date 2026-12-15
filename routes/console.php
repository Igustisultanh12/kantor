<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Jadwal Rutin Otomatis: Pengingat Pembayaran Cicilan Koperasi SINDEN Setiap Tanggal 1 Pukul 07:00 WIB
Schedule::command('koperasi:send-reminders')->monthlyOn(1, '07:00');

// Jadwal Rutin Otomatis: Hapus / Nonaktifkan Tautan Tamu yang Telah Melewati Batas Waktu Setiap Jam
Schedule::call(function () {
    \App\Models\BackupShare::where('allow_guest', true)
        ->whereNotNull('guest_expires_at')
        ->where('guest_expires_at', '<=', now())
        ->update([
            'allow_guest' => false,
            'guest_expires_at' => null,
        ]);
})->hourly()->name('cleanup-expired-guest-shares');

// API Integrasi: kirim ulang webhook yang gagal/tertunda (jeda bertahap), dan bersihkan log lama.
Artisan::command('api:webhooks-retry', function () {
    $sent = \App\Support\ApiWebhooks::retryDue();
    $this->info("Webhook terkirim: {$sent}");
})->purpose('Kirim ulang webhook API Integrasi yang jatuh tempo');

Artisan::command('api:prune', function () {
    $logs = \App\Models\ApiRequestLog::where('created_at', '<', now()->subDays(90))->delete();
    $tomb = \App\Models\ApiTombstone::where('deleted_at', '<', now()->subDays(180))->delete();
    $hooks = \App\Models\ApiWebhookDelivery::where('status', '!=', 'pending')->where('updated_at', '<', now()->subDays(30))->delete();
    $this->info("Dihapus: {$logs} log, {$tomb} catatan hapus, {$hooks} riwayat webhook");
})->purpose('Bersihkan log API Integrasi lama');

Schedule::command('api:webhooks-retry')->everyMinute()->withoutOverlapping()->name('api-webhooks-retry');
Schedule::command('api:prune')->dailyAt('02:30')->name('api-prune');

// Log WhatsApp lebih dari 90 hari dihapus.
Schedule::call(fn () => \Illuminate\Support\Facades\Schema::hasTable('whatsapp_logs')
    && \App\Models\WhatsappLog::where('created_at', '<', now()->subDays(90))->delete())
    ->dailyAt('02:40')->name('prune-whatsapp-logs');

// Chat pemohon yang sudah lama tidak aktif dihapus beserta pesannya.
Schedule::call(fn () => \Illuminate\Support\Facades\Schema::hasTable('chat_pemohon')
    && \App\Models\ChatPemohon::where('updated_at', '<', now()->subDays(\App\Models\ChatPemohon::SIMPAN_HARI))->delete())
    ->dailyAt('02:45')->name('prune-chat-pemohon');

// Potongan unggahan (web & API) yang tertinggal lebih dari 24 jam.
Schedule::call(fn () => \App\Services\BackupStorageService::cleanupAllStaleChunks())->hourly()->name('cleanup-stale-chunks');
