<?php

namespace App\Support;

/**
 * Gembok halaman Integrasi API: membuat klien, memutar kunci, mengubah hak/penyimpanan, mengaktifkan,
 * dan menghapus klien wajib kata sandi + OTP WhatsApp. Terbuka 10 menit, bisa dikunci manual.
 */
class IntegrasiApiOtp extends GembokOtp
{
    protected static function kunciSesi(): string
    {
        return 'integrasi_api';
    }

    protected static function pesan(string $kode): string
    {
        return "*SI SINDEN: KODE VERIFIKASI INTEGRASI API*\n\n" .
               "Kode OTP Anda: *{$kode}*\n\n" .
               "Kode ini untuk membuka pengaturan akses aplikasi lain (kunci API) dan berlaku 5 menit. " .
               "Jangan berikan kode ini kepada siapa pun. Bila Anda tidak sedang mengatur Integrasi API, segera ganti kata sandi akun Anda.";
    }

    protected static function pesanTerbuka(): string
    {
        return 'Gembok terbuka selama 10 menit.';
    }
}
