<?php

namespace App\Services;

use App\Models\WhatsappLog;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WhatsappService
{
    public const TERKIRIM = 'terkirim';
    /** Gateway tidak sempat membalas atau error saat mengirim: pesan bisa jadi tetap sampai. */
    public const TIDAK_PASTI = 'tidak_pasti';
    public const GAGAL = 'gagal';

    /**
     * Mengirim pesan WA via Server Node.js Internal (Port 3000)
     *
     * @param  bool  $essential  true untuk pesan wajib (mis. kode verifikasi) yang
     *                           tetap dikirim walau notifikasi WA dimatikan Admin.
     * @return bool  true bila gateway menerima pesan.
     */
    public static function sendMessage($target, $message, $sessionId = null, bool $essential = false): bool
    {
        return self::kirim($target, $message, $sessionId, $essential) === self::TERKIRIM;
    }

    /**
     * Seperti sendMessage(), tetapi membedakan "pasti gagal" dari "tidak pasti". Dipakai OTP: kode yang
     * mungkin sudah sampai ke HP harus tetap bisa dipakai.
     *
     * @return self::TERKIRIM|self::TIDAK_PASTI|self::GAGAL
     */
    public static function kirim($target, $message, $sessionId = null, bool $essential = false): string
    {
        // 0. Cek Pengaturan Master Admin (wa_notifications_enabled)
        $enabled = \App\Models\Setting::where('key', 'wa_notifications_enabled')->value('value') ?? '1';
        if ($enabled === '0' && !$essential) {
            Log::info("WhatsappService: Notifikasi WA diblokir oleh Admin (Status Master: NONAKTIF). Target: {$target}");
            WhatsappLog::catat($target, self::GAGAL, $message, $essential, 'Notifikasi WA dimatikan di Pengaturan');
            return self::GAGAL;
        }

        if (empty($target)) {
            Log::warning("WhatsappService: Target phone number is empty.");
            WhatsappLog::catat(null, self::GAGAL, $message, $essential, 'Nomor tujuan kosong');
            return self::GAGAL;
        }

        // 1. Bersihkan nomor (hilangkan spasi, strip, tanda plus, dll)
        $phone = preg_replace('/[^0-9]/', '', $target);

        // 2. Normalisasi nomor Indonesia (08xxx -> 628xxx)
        if (str_starts_with($phone, '0')) {
            $phone = '62' . substr($phone, 1);
        }

        // 3. Kirim perintah ke Server Node.js (wa-gateway)
        try {
            $payload = [
                'number' => $phone,
                'msg'    => $message
            ];
            if (!empty($sessionId)) {
                $payload['session'] = $sessionId;
            }

            $response = Http::timeout(10)->get("http://127.0.0.1:3000/send", $payload);

            if ($response->successful()) {
                Log::info("WA Terkirim ke: {$phone}");
                WhatsappLog::catat($phone, self::TERKIRIM, $message, $essential);
                return self::TERKIRIM;
            }
            Log::error("Server WA Port 3000 merespon gagal: " . $response->body());
            // Ambil teks alasan dari JSON gateway bila ada ("message"/"error"), selain itu isi mentahnya.
            $teks = $response->json('message') ?? $response->json('error') ?? trim(strip_tags($response->body()));
            $alasan = 'Gateway HTTP ' . $response->status() . ': ' . mb_substr(is_string($teks) ? $teks : json_encode($teks), 0, 200);
            if ($teks === 'bad-request') {
                $alasan .= ' (ditolak server WhatsApp: cek nomor tujuan atau sambungkan ulang sesi WA)';
            }
            // 503 = tidak ada sesi WhatsApp; 4xx = permintaan ditolak. 500 bisa terjadi setelah pesan keluar.
            if ($response->serverError() && $response->status() !== 503) {
                WhatsappLog::catat($phone, self::TIDAK_PASTI, $message, $essential, $alasan);
                return self::TIDAK_PASTI;
            }
            WhatsappLog::catat($phone, self::GAGAL, $message, $essential, $alasan);
            return self::GAGAL;

        } catch (\Exception $e) {
            Log::error("Koneksi ke Server WA Gagal: " . $e->getMessage());
            // cURL 28 = batas waktu habis saat menunggu balasan; permintaannya sudah diterima gateway.
            if (str_contains($e->getMessage(), 'cURL error 28')) {
                WhatsappLog::catat($phone, self::TIDAK_PASTI, $message, $essential, 'Gateway tidak membalas dalam 10 detik (pesan mungkin tetap terkirim)');
                return self::TIDAK_PASTI;
            }
            WhatsappLog::catat($phone, self::GAGAL, $message, $essential, str_contains($e->getMessage(), 'cURL error 7') ? 'Gateway WhatsApp tidak berjalan (port 3000 tidak bisa dihubungi)' : $e->getMessage());
            return self::GAGAL;
        }

        return self::GAGAL;
    }
}