<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/** Riwayat pengiriman WhatsApp lewat gateway (terkirim / tidak pasti / gagal). Isi pesan disimpan terenkripsi, kode rahasia disamarkan. */
class WhatsappLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['phone', 'status', 'summary', 'body', 'source', 'error', 'essential', 'user_id'];

    protected $hidden = ['body'];

    protected $casts = ['essential' => 'boolean', 'body' => 'encrypted'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** Asal pesan untuk ditampilkan. Log lama dari proses setelah respons terlanjur berisi potongan kode. */
    public function asal(): ?string
    {
        return $this->source === null || preg_match('/^[\w.-]+(:(\d+|\?))?$/', $this->source) || $this->source === \App\Console\Commands\ImporLogWhatsapp::SUMBER
            ? $this->source : 'Proses latar belakang';
    }

    /** Catat satu pengiriman. Tidak pernah melempar error: pengiriman WA tidak boleh gagal karena log. */
    public static function catat(?string $phone, string $status, ?string $message, bool $essential, ?string $error = null): void
    {
        try {
            // Satu bentuk nomor (62...) supaya pesan ke nomor yang sama terkumpul dalam satu kelompok.
            $phone = $phone !== null ? preg_replace('/^0/', '62', preg_replace('/\D/', '', $phone)) : null;
            $phone = $phone === '' ? null : $phone;
            static::create([
                'phone' => $phone !== null ? mb_substr($phone, 0, 32) : null,
                'status' => $status,
                'summary' => static::ringkas($message),
                // Kolom body baru ada setelah migrasi; sebelum itu log tetap harus tercatat.
                ...(Schema::hasColumn('whatsapp_logs', 'body') ? ['body' => static::samarkanIsi($message)] : []),
                'source' => static::sumber(),
                'error' => static::bersihkanError($error),
                'essential' => $essential,
                'user_id' => auth()->id(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('WhatsappLog: gagal mencatat log: ' . $e->getMessage());
        }
    }

    /**
     * Pesan error tanpa URL: error cURL memuat alamat gateway lengkap dengan isi pesan (msg=...),
     * termasuk kode OTP/token. Alamat dibuang, sisanya dipotong 255 karakter.
     */
    public static function bersihkanError(?string $error): ?string
    {
        if ($error === null) {
            return null;
        }
        $error = preg_replace('#\s*\(see https?://\S+\)#i', '', $error);
        $error = preg_replace('#\s*for https?://\S+#i', '', $error);
        $error = preg_replace('#https?://\S+#i', '[alamat disembunyikan]', $error);
        $error = preg_replace('/\bmsg=\S+/i', 'msg=[disembunyikan]', $error);
        $error = trim($error);
        return $error === '' ? null : mb_substr($error, 0, 255);
    }

    /** Isi pesan untuk disimpan: kode OTP, token, kata sandi, dan link rahasia diganti titik. */
    public static function samarkanIsi(?string $message): ?string
    {
        if ($message === null || trim($message) === '') {
            return null;
        }
        // Link: nilai query dan bagian alamat yang berupa token acak (mis. link folder berbagi).
        $isi = preg_replace_callback('#https?://[^\s*<>]+#iu', function ($m) {
            $url = preg_replace('/([?&][^=&\s]+=)[^&\s]+/', '$1••••', $m[0]);
            return preg_replace('#(?<=/)(?:[A-Za-z0-9]{20,}|(?=[\w-]*\d)[\w-]{16,})#', '••••', $url);
        }, $message);
        // "Token: *AB12CD*", "Kode OTP Anda: *123456*", "KODE AKSES: *123456*"
        $isi = preg_replace(
            '/\b((?:token|otp|pin|password|kata sandi|sandi|kode (?:otp|akses|verifikasi|masuk))(?: anda)?[ *_]*[:=][\s*_]*)[^\s*_]+/iu',
            '$1••••',
            $isi
        );
        // Kode 6 angka yang berdiri sendiri, mis. di baris setelah "Kode OTP verifikasi Anda adalah:".
        if (preg_match('/\b(otp|kode|verifikasi)\b/iu', $isi)) {
            $isi = preg_replace('/(?<!\d)\d{6}(?!\d)/', '••••••', $isi);
        }
        return mb_substr($isi, 0, 5000);
    }

    /** Baris pertama pesan tanpa format WA; angka 4+ digit dan token huruf-angka disamarkan. */
    public static function ringkas(?string $message): ?string
    {
        if ($message === null) {
            return null;
        }
        $baris = collect(preg_split('/\R/', $message))->map(fn ($b) => trim(str_replace(['*', '_', '~'], '', $b)))->first(fn ($b) => $b !== '');
        if ($baris === null) {
            return null;
        }
        $baris = preg_replace('/\d{4,}/', '••••', $baris);
        $baris = preg_replace('/\b(?=[A-Za-z0-9-]*\d)(?=[A-Za-z0-9-]*[A-Za-z])[A-Za-z0-9-]{5,}\b/', '••••', $baris);
        return mb_substr($baris, 0, 160);
    }

    /** Berkas & baris yang memanggil WhatsappService (mis. "GembokOtp:48"), untuk tahu asal pesan. */
    private static function sumber(): ?string
    {
        $pemanggil = null;
        $jejak = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12);
        foreach ($jejak as $i => $f) {
            if (($f['class'] ?? null) === \App\Services\WhatsappService::class && isset($f['file'])) {
                $pemanggil = $f + ['kelas' => $jejak[$i + 1]['class'] ?? null]; // ambil yang terluar: sendMessage() memanggil kirim()
            }
        }
        if ($pemanggil === null) {
            return null;
        }
        // Dikirim dari dispatch(fn): 'file' berisi kode closure, bukan nama berkas.
        if (str_starts_with($pemanggil['file'], 'laravel-serializable-closure')) {
            return $pemanggil['kelas'] ? mb_substr(class_basename($pemanggil['kelas']), 0, 120) : null;
        }
        return mb_substr(basename($pemanggil['file'], '.php') . ':' . ($pemanggil['line'] ?? '?'), 0, 120);
    }
}
