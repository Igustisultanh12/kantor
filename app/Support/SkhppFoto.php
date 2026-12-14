<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Pas foto SKHPP (diunggah pemohon, petugas, atau Admin) disimpan di storage/app/private, di luar web root,
 * dan hanya bisa dibuka lewat rute yang wajib login / kunci API.
 *
 * Foto lama di disk public tetap terbaca sampai dipindahkan dengan perintah skhpp:pindah-foto.
 */
class SkhppFoto
{
    public const DISK = 'local';
    public const DISK_LAMA = 'public';
    public const FOLDER = 'skhpp_photos';

    public static function simpan(UploadedFile $file): string
    {
        $path = $file->store(self::FOLDER, self::DISK);
        if (!$path) {
            throw new \RuntimeException('Foto SKHPP gagal disimpan di server.');
        }
        return $path;
    }

    /** @param array<string|null> $paths */
    public static function hapus(array $paths): void
    {
        foreach (array_filter($paths) as $path) {
            Storage::disk(self::DISK)->delete($path);
            Storage::disk(self::DISK_LAMA)->delete($path);
        }
    }

    /** Disk tempat foto berada, atau null bila berkasnya tidak ada. */
    private static function disk(?string $path): ?\Illuminate\Contracts\Filesystem\Filesystem
    {
        foreach ($path ? [self::DISK, self::DISK_LAMA] : [] as $nama) {
            if (Storage::disk($nama)->exists($path)) {
                return Storage::disk($nama);
            }
        }
        return null;
    }

    public static function isi(?string $path): ?string
    {
        return self::disk($path)?->get($path);
    }

    /** Lokasi berkas di server, atau null bila tidak ada. */
    public static function lokasi(?string $path): ?string
    {
        return self::disk($path)?->path($path);
    }

    /** Tampilkan foto di browser (rute wajib login). */
    public static function respons(?string $path)
    {
        $lokasi = self::lokasi($path);
        abort_if($lokasi === null, 404);

        return response()->file($lokasi, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
