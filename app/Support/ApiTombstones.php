<?php

namespace App\Support;

use App\Models\ApiTombstone;
use App\Models\Backup;
use App\Models\Letter;
use App\Models\LetterLog;
use App\Models\ScSubmission;
use App\Models\Skhpp;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Mencatat data yang dihapus agar aplikasi luar yang sinkron incremental (GET /api/v1/deleted) ikut menghapusnya.
 * Hapus lewat model (->delete()) tercatat otomatis; hapus massal lewat query builder harus memanggil record()
 * sendiri (mis. BackupController::revokePc).
 */
class ApiTombstones
{
    public const RESOURCES = [
        'letters' => Letter::class,
        'letter-numbers' => LetterLog::class,
        'skhpp' => Skhpp::class,
        'sc-submissions' => ScSubmission::class,
        'storage-items' => Backup::class,
    ];

    private static ?bool $ready = null;

    public static function register(): void
    {
        Letter::deleted(fn (Letter $m) => self::record('letters', $m->id, null, ApiPayload::letterIsSecret($m)));
        LetterLog::deleted(fn (LetterLog $m) => self::record('letter-numbers', $m->id, null, ApiPayload::letterNumberIsSecret($m)));
        Letter::updated(fn (Letter $m) => self::reclassify('letters', $m, ApiPayload::letterIsSecret(...)));
        LetterLog::updated(fn (LetterLog $m) => self::reclassify('letter-numbers', $m, ApiPayload::letterNumberIsSecret(...)));
        Skhpp::deleted(fn (Skhpp $m) => self::record('skhpp', $m->id));
        ScSubmission::deleted(fn (ScSubmission $m) => self::record('sc-submissions', $m->id));
        Backup::deleted(fn (Backup $m) => self::record('storage-items', $m->id, $m->pc_id));
    }

    public static function record(string $resource, int $id, ?int $pcId = null, bool $secret = false): void
    {
        self::recordMany($resource, [$id], $pcId, $secret);
    }

    /** @param iterable<int> $ids */
    public static function recordMany(string $resource, iterable $ids, ?int $pcId = null, bool $secret = false): void
    {
        if (!self::ready()) {
            return;
        }
        $now = now();
        $rows = [];
        foreach ($ids as $id) {
            $rows[] = ['resource' => $resource, 'record_id' => (int) $id, 'pc_id' => $pcId, 'is_secret' => $secret, 'deleted_at' => $now];
        }
        try {
            foreach (array_chunk($rows, 500) as $chunk) {
                ApiTombstone::insert($chunk);
            }
        } catch (\Throwable $e) {
            // Penghapusan data utama tidak boleh gagal karena catatan sinkron.
            Log::warning('[API_V1] Gagal mencatat data terhapus: ' . $e->getMessage());
        }
    }

    /**
     * Surat biasa yang menjadi RAHASIA "terhapus" bagi klien tanpa izin RAHASIA, agar salinannya ikut dibuang.
     * Klien berizin RAHASIA tidak melihat catatan ini (datanya masih ada). Bila kembali biasa, catatan ditarik.
     *
     * @param callable(Model): bool $isSecret
     */
    private static function reclassify(string $resource, Model $m, callable $isSecret): void
    {
        // Saat event "updated", getRawOriginal() masih berisi nilai sebelum diubah.
        $before = (new ($m::class))->setRawAttributes($m->getRawOriginal());
        $now = $isSecret($m);
        if ($isSecret($before) === $now || !self::ready()) {
            return;
        }
        try {
            ApiTombstone::where('resource', $resource)->where('record_id', $m->getKey())->where('is_reclassified', true)->delete();
            if ($now) {
                ApiTombstone::create(['resource' => $resource, 'record_id' => $m->getKey(), 'is_secret' => false, 'is_reclassified' => true, 'deleted_at' => now()]);
            }
        } catch (\Throwable $e) {
            Log::warning('[API_V1] Gagal mencatat perubahan klasifikasi: ' . $e->getMessage());
        }
    }

    private static function ready(): bool
    {
        try {
            return self::$ready ??= Schema::hasTable('api_tombstones');
        } catch (\Throwable) {
            return false;
        }
    }

    /** Untuk tes: periksa ulang keberadaan tabel. */
    public static function reset(): void
    {
        self::$ready = null;
    }
}
