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
                'error' => $error !== null ? mb_substr($error, 0, 255) : null,
                'essential' => $essential,
                'user_id' => auth()->id(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('WhatsappLog: gagal mencatat log: ' . $e->getMessage());
        }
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
