<?php

namespace App\Support;

use App\Models\User;
use App\Services\WhatsappService;
use Illuminate\Support\Facades\Hash;

/**
 * Gembok pengaturan sensitif: Admin harus lolos kata sandi (dicek controller) lalu OTP WhatsApp.
 * Kode disimpan sebagai hash di sesi, berlaku 5 menit, maksimal 5 kali salah.
 * Setelah lolos, gembok terbuka IZIN_DETIK. Turunan menentukan kunci sesi dan isi pesan.
 */
abstract class GembokOtp
{
    public const BERLAKU_DETIK = 300;
    public const JEDA_KIRIM_DETIK = 60;
    public const MAKS_SALAH = 5;
    public const IZIN_DETIK = 600;

    /** Kunci sesi kode OTP dan izin (berbeda per gembok). */
    abstract protected static function kunciSesi(): string;

    /** Isi pesan WhatsApp untuk kode $kode. */
    abstract protected static function pesan(string $kode): string;

    /** Pesan setelah gembok terbuka. */
    protected static function pesanTerbuka(): string
    {
        return 'Gembok terbuka.';
    }

    /** @return array{ok: bool, pesan: string, tunggu?: int} */
    public static function kirim(User $user): array
    {
        if (empty($user->phone)) {
            return ['ok' => false, 'pesan' => 'Nomor WhatsApp Anda belum terdaftar di profil. Lengkapi dulu di menu Profil.'];
        }

        $kunciOtp = static::kunciSesi() . '_otp';
        $lama = session($kunciOtp);
        if ($lama && now()->timestamp - ($lama['dikirim'] ?? 0) < static::JEDA_KIRIM_DETIK) {
            $tunggu = static::JEDA_KIRIM_DETIK - (now()->timestamp - $lama['dikirim']);
            return ['ok' => false, 'pesan' => "Tunggu {$tunggu} detik sebelum meminta kode baru.", 'tunggu' => $tunggu];
        }

        $kode = (string) random_int(100000, 999999);
        $hasil = WhatsappService::kirim($user->phone, static::pesan($kode), null, true);
        if ($hasil === WhatsappService::GAGAL) {
            return ['ok' => false, 'pesan' => 'Kode OTP gagal dikirim ke WhatsApp. Coba lagi beberapa saat lagi.'];
        }

        session([$kunciOtp => [
            'user_id' => $user->id,
            'hash' => Hash::make($kode),
            'kedaluwarsa' => now()->timestamp + static::BERLAKU_DETIK,
            'dikirim' => now()->timestamp,
            'salah' => 0,
        ]]);

        if ($hasil === WhatsappService::TIDAK_PASTI) {
            return ['ok' => true, 'pesan' => 'WhatsApp lambat merespons. Bila kode sudah masuk ke ' . SpJagaRevisiOtp::samarkan($user->phone) . ', masukkan di sini. Bila belum, tunggu 1 menit lalu kirim ulang.'];
        }

        return ['ok' => true, 'pesan' => 'Kode OTP dikirim ke WhatsApp ' . SpJagaRevisiOtp::samarkan($user->phone) . '.'];
    }

    /** @return array{ok: bool, pesan: string} */
    public static function verifikasi(User $user, string $kode): array
    {
        $kunciOtp = static::kunciSesi() . '_otp';
        $data = session($kunciOtp);
        if (!$data || (int) ($data['user_id'] ?? 0) !== (int) $user->id || now()->timestamp > ($data['kedaluwarsa'] ?? 0)) {
            session()->forget($kunciOtp);
            return ['ok' => false, 'pesan' => 'Kode OTP tidak berlaku atau sudah kedaluwarsa. Minta kode baru.'];
        }

        if (!Hash::check(trim($kode), $data['hash'])) {
            $data['salah'] = ($data['salah'] ?? 0) + 1;
            if ($data['salah'] >= static::MAKS_SALAH) {
                session()->forget($kunciOtp);
                return ['ok' => false, 'pesan' => 'Terlalu banyak kode salah. Minta kode baru.'];
            }
            session([$kunciOtp => $data]);
            return ['ok' => false, 'pesan' => 'Kode OTP salah. Sisa percobaan: ' . (static::MAKS_SALAH - $data['salah']) . '.'];
        }

        session()->forget($kunciOtp);
        session([static::kunciSesi() . '_izin' => ['user_id' => $user->id, 'sampai' => now()->timestamp + static::IZIN_DETIK]]);

        return ['ok' => true, 'pesan' => static::pesanTerbuka()];
    }

    public static function terbuka(User $user): bool
    {
        $izin = session(static::kunciSesi() . '_izin');
        return $izin && (int) ($izin['user_id'] ?? 0) === (int) $user->id && now()->timestamp <= ($izin['sampai'] ?? 0);
    }

    /** Detik tersisa sebelum gembok terkunci lagi (0 bila terkunci). */
    public static function sisaDetik(User $user): int
    {
        if (!static::terbuka($user)) {
            return 0;
        }
        return max(0, (int) (session(static::kunciSesi() . '_izin')['sampai'] ?? 0) - now()->timestamp);
    }

    /** Gembok terkunci lagi (setelah simpan atau dikunci manual). */
    public static function kunci(): void
    {
        session()->forget([static::kunciSesi() . '_otp', static::kunciSesi() . '_izin']);
    }
}
