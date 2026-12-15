<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/** Riwayat pengiriman WhatsApp lewat gateway (terkirim / tidak pasti / gagal). Isi pesan tidak disimpan. */
class WhatsappLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['phone', 'status', 'summary', 'source', 'error', 'essential', 'user_id'];

    protected $casts = ['essential' => 'boolean'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** Catat satu pengiriman. Tidak pernah melempar error: pengiriman WA tidak boleh gagal karena log. */
    public static function catat(?string $phone, string $status, ?string $message, bool $essential, ?string $error = null): void
    {
        try {
            static::create([
                'phone' => $phone !== null ? mb_substr($phone, 0, 32) : null,
                'status' => $status,
                'summary' => static::ringkas($message),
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
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12) as $f) {
            if (($f['class'] ?? null) === \App\Services\WhatsappService::class && isset($f['file'])) {
                $pemanggil = $f; // ambil yang terluar: sendMessage() memanggil kirim()
            }
        }
        if ($pemanggil === null) {
            return null;
        }
        return mb_substr(basename($pemanggil['file'], '.php') . ':' . ($pemanggil['line'] ?? '?'), 0, 120);
    }
}
