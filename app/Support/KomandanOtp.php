<?php

namespace App\Support;

/**
 * Gembok identitas Komandan di Pengaturan: Admin harus lolos kata sandi (dicek controller) lalu OTP WhatsApp.
 * Kode disimpan sebagai hash di sesi, berlaku 5 menit, maksimal 5 kali salah.
 * Setelah lolos, gembok terbuka 10 menit untuk satu kali simpan.
 */
class KomandanOtp extends GembokOtp
{
    protected static function kunciSesi(): string
    {
        return 'komandan';
    }

    protected static function pesan(string $kode): string
    {
        return "*SI SINDEN: KODE VERIFIKASI UBAH IDENTITAS KOMANDAN*\n\n" .
               "Kode OTP Anda: *{$kode}*\n\n" .
               "Kode ini untuk membuka pengubahan nama Komandan dan berlaku 5 menit. " .
               "Jangan berikan kode ini kepada siapa pun. Bila Anda tidak sedang mengubah data Komandan, segera ganti kata sandi akun Anda.";
    }

    protected static function pesanTerbuka(): string
    {
        return 'Gembok terbuka. Silakan ubah data Komandan.';
    }
}
