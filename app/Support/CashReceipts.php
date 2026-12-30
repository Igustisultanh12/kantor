<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;

/**
 * Lampiran struk/nota transaksi kas (Buku Kas & Kas Unit Teknis).
 * Format penyimpanan sama dengan web (CashController/TechnicalUnitCashController):
 * kolom `receipt_path` berisi JSON array path (berkasnya di BerkasRahasia), atau string tunggal (data lama).
 */
class CashReceipts
{
    public const MAX_FILES = 10;
    public const RULES = [
        'keep' => 'nullable|array|max:' . self::MAX_FILES,
        'keep.*' => 'string|max:500',
        'receipt_files' => 'nullable|array|max:' . self::MAX_FILES,
        'receipt_files.*' => 'file|mimes:jpeg,jpg,png,pdf|max:20480',
    ];

    /** @return list<string> */
    public static function paths(Model $cash): array
    {
        $raw = $cash->getRawOriginal('receipt_path') ?? $cash->receipt_path;
        if (is_array($raw)) {
            $list = $raw;
        } elseif (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $list = is_array($decoded) ? $decoded : [$raw];
        } else {
            $list = [];
        }
        return array_values(array_filter(array_map('strval', $list), fn ($p) => $p !== ''));
    }

    /** Data lampiran untuk aplikasi Android (tautan bertanda tangan) atau halaman web ($web: wajib login). */
    public static function payload(Model $cash, bool $web = false): array
    {
        return array_map(fn (string $path) => [
            'path' => $path,
            'url' => $web ? BerkasRahasia::url($path) : BerkasRahasia::urlTertanda($path),
            'name' => basename($path),
            'is_pdf' => str_ends_with(strtolower($path), '.pdf'),
        ], self::paths($cash));
    }

    /**
     * Simpan susunan lampiran baru: [keep] = path lama yang dipertahankan,
     * [files] = unggahan baru. Berkas lama yang tidak dipertahankan dihapus.
     *
     * @param  list<string>  $keep
     * @param  list<UploadedFile>  $files
     */
    public static function sync(Model $cash, array $keep, array $files, string $dir): array
    {
        $current = self::paths($cash);
        // Hanya path milik transaksi ini yang boleh dipertahankan.
        $kept = array_values(array_intersect($current, $keep));
        if (count($kept) + count($files) > self::MAX_FILES) {
            throw new \InvalidArgumentException('Maksimal ' . self::MAX_FILES . ' lampiran per transaksi.');
        }

        $stored = [];
        foreach ($files as $file) {
            $stored[] = BerkasRahasia::simpan($file, $dir);
        }

        BerkasRahasia::hapus(array_diff($current, $kept));

        $final = array_merge($kept, $stored);
        $cash->forceFill(['receipt_path' => $final ? json_encode($final) : null])->save();

        return self::payload($cash->fresh());
    }

    public static function deleteAll(Model $cash): void
    {
        BerkasRahasia::hapus(self::paths($cash));
    }
}
