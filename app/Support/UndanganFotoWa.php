<?php

namespace App\Support;

use App\Models\SkhppPhotoRequest;
use App\Services\WhatsappService;

/**
 * WhatsApp ke pemohon berisi petunjuk mengunggah pas foto. Nomor identitas, tanggal lahir, dan token link tidak
 * pernah ditulis di pesan: pesan bisa diteruskan atau dibaca orang lain.
 */
class UndanganFotoWa
{
    /** Dikirim setelah respons, supaya QR langsung tampil walau gateway WA lambat. Hasilnya dibaca panel lewat wa_status. */
    public static function kirim(SkhppPhotoRequest $r, bool $ulang = false): void
    {
        if (blank($r->no_wa)) {
            $r->forceFill(['wa_status' => null, 'wa_at' => null])->save();
            return;
        }
        $r->forceFill(['wa_status' => 'mengirim', 'wa_at' => now()])->save();

        dispatch(function () use ($r, $ulang) {
            try {
                $hasil = WhatsappService::kirim($r->no_wa, self::pesan($r, $ulang));
            } catch (\Throwable $e) {
                report($e);
                $hasil = WhatsappService::GAGAL;
            }
            // Hanya kolom WA: pemohon bisa saja sudah mengunggah foto selagi pesan dikirim.
            SkhppPhotoRequest::whereKey($r->id)->update(['wa_status' => $hasil, 'wa_at' => now()]);
        })->afterResponse();
    }

    public static function pesan(SkhppPhotoRequest $r, bool $ulang = false): string
    {
        $admintel = config('services.admintel.url');
        $langkah = $admintel
            ? [
                "Buka {$admintel}",
                'Isi ' . ($r->jenis_identitas ?: 'nomor identitas') . ' dan tanggal lahir Anda, lalu tekan *Masuk*',
                'Pilih menu *Upload foto SKHPP*',
                'Pilih foto atau buka kamera, lalu tekan *Kirim foto*',
            ]
            : ["Buka {$r->link()}", 'Pilih foto, lalu kirim'];

        return implode("\n", array_filter([
            '*PERMINTAAN PAS FOTO SKHPP*',
            '*DENINTEL KODAERAL V*',
            '',
            "Yth. *{$r->nama}*",
            '',
            $ulang
                ? 'Pas foto yang Anda kirim perlu diganti. Mohon kirim foto baru' . ($admintel ? ' melalui aplikasi ADMINTEL.' : '.')
                : 'Pengajuan SKHPP Anda sedang diproses. Mohon kirim pas foto' . ($admintel ? ' melalui aplikasi ADMINTEL.' : '.'),
            '',
            '*Caranya:*',
            ...array_map(fn ($i, $l) => ($i + 1) . ". {$l}", array_keys($langkah), $langkah),
            '',
            $r->is_pernikahan ? 'Siapkan 2 foto: calon suami dan calon istri.' : null,
            'Foto menghadap depan, wajah terlihat jelas, latar polos, format JPG atau PNG.',
            '',
            $admintel ? 'Petugas tidak pernah meminta kata sandi atau kode OTP. Pastikan alamat yang Anda buka adalah ' . parse_url($admintel, PHP_URL_HOST) . '.' : null,
            'Terima kasih.',
        ], fn ($b) => $b !== null));
    }
}