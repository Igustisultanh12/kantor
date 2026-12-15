<?php

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Berkas pengajuan SC (PDF SKHPP bertanda tangan & petinjau SC) di storage/app/private, di luar web root.
 * Berkas lama di disk public tetap terbaca sampai dipindahkan dengan perintah sc:pindah-berkas.
 */
class ScBerkas
{
    public const DISK = 'local';
    public const DISK_LAMA = 'public';
    public const FOLDER = 'sc_documents';

    public static function simpan(UploadedFile $file): string
    {
        $path = $file->store(self::FOLDER, self::DISK);
        if (!$path) {
            throw new \RuntimeException('Berkas SC gagal disimpan di server.');
        }
        return $path;
    }

    /** Hapus berkas beserta salinan ber-watermark-nya. */
    public static function hapus(?string $path): void
    {
        if (!$path) {
            return;
        }
        foreach ([self::DISK, self::DISK_LAMA] as $disk) {
            Storage::disk($disk)->delete([$path, self::FOLDER . '/wm_' . basename($path)]);
        }
    }

    /** Disk tempat berkas berada, atau null bila tidak ada. */
    public static function disk(?string $path): ?Filesystem
    {
        foreach ($path ? [self::DISK, self::DISK_LAMA] : [] as $nama) {
            if (Storage::disk($nama)->exists($path)) {
                return Storage::disk($nama);
            }
        }
        return null;
    }

    public static function lokasi(?string $path): ?string
    {
        return self::disk($path)?->path($path);
    }

    /** Tampilkan PDF di browser tanpa disimpan di cache. */
    public static function respons(?string $path, string $nama)
    {
        $lokasi = self::lokasi($path);
        abort_if($lokasi === null, 404, 'Berkas tidak ditemukan.');

        return response()->file($lokasi, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $nama . '"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-Robots-Tag' => 'noindex, nofollow, nosnippet',
        ]);
    }
}
