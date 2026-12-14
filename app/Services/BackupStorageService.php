<?php

namespace App\Services;

use App\Models\Backup;
use App\Models\Pc;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Logika simpan/hapus berkas Penyimpanan (PC Backup) yang dipakai bersama oleh web (BackupController)
 * dan API Integrasi (/api/v1/storage). Satu sumber aturan: ekstensi terlarang, pemeriksaan isi berkas,
 * kuota PC, enkripsi di disk, dan pencatatan pemakaian kuota.
 *
 * Kesalahan yang boleh ditampilkan ke pengguna dilempar sebagai StorageException (pesan aman).
 */
class BackupStorageService
{
    /** Batas satu berkas: 20 GB. */
    public const MAX_FILE_BYTES = 21474836480;

    public const BLOCKED_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'phps', 'pht',
        'inc', 'exe', 'bat', 'cmd', 'sh', 'bash', 'zsh', 'vbs', 'vbe', 'js', 'jse',
        'wsf', 'wsh', 'scr', 'ps1', 'ps2', 'psc1', 'cgi', 'pl', 'py', 'pyc', 'dll',
        'jar', 'so', 'htaccess', 'htpasswd', 'ini', 'conf', 'asp', 'aspx', 'jsp', 'jspx',
    ];

    /** Nama berkas aman (tanpa folder, "..", atau karakter nol). Null bila ditolak. */
    public static function cleanFileName(string $name): ?string
    {
        $clean = basename(str_replace('\\', '/', $name));
        if ($clean === '' || $clean !== $name || str_contains($name, '..') || str_contains($name, "\0")) {
            return null;
        }
        return $clean;
    }

    public static function isBlockedExtension(string $fileName): bool
    {
        return in_array(strtolower(pathinfo($fileName, PATHINFO_EXTENSION)), self::BLOCKED_EXTENSIONS, true);
    }

    /** Folder induk harus folder di PC yang sama. Null = akar. */
    public function resolveParent(Pc $pc, $parentId): ?Backup
    {
        if ($parentId === null || $parentId === '' || $parentId === 'null') {
            return null;
        }
        if (!is_numeric($parentId)) {
            throw new StorageException('Folder tujuan tidak valid.');
        }
        $parent = Backup::where('id', (int) $parentId)->where('pc_id', $pc->id)->first();
        if (!$parent || !$parent->is_folder) {
            throw new StorageException('Folder tujuan tidak ditemukan di penyimpanan ini.');
        }
        return $parent;
    }

    public function assertQuota(Pc $pc, int $bytes): void
    {
        if (($pc->current_usage + $bytes) > $pc->max_quota) {
            throw new StorageException('Penyimpanan Penuh! Kapasitas ' . self::formatBytes((int) $pc->max_quota) . ' terlampaui.');
        }
    }

    /**
     * Periksa, enkripsi, lalu simpan berkas sementara $sourcePath sebagai item penyimpanan.
     * Berkas sumber tidak dihapus (pemanggil yang membersihkan).
     */
    public function storeFile(Pc $pc, string $sourcePath, string $fileName, ?Backup $parent, ?string $extension = null): Backup
    {
        $size = (int) filesize($sourcePath);
        $this->assertQuota($pc, $size);

        $remainingQuota = (int) ($pc->max_quota - $pc->current_usage);
        try {
            // Anti-malware, magic bytes, ekstensi ganda, anti-polyglot.
            FileSecurityService::validateFileSafety($sourcePath, $fileName, $remainingQuota);
        } catch (\Exception $e) {
            Log::warning("Penyusupan berkas diblokir pada PC ID {$pc->id}: " . $e->getMessage());
            throw new StorageException($e->getMessage(), 0, $e);
        }

        $uniquePrefix = time() . '_' . substr(uniqid(), -6);
        $relativeSubPath = 'backups/' . $pc->id . '/' . $uniquePrefix . '_' . $fileName;
        $destFullPath = FileSecurityService::verifySafeStoragePath($relativeSubPath);

        FileSecurityService::encryptAndStoreFile($sourcePath, $destFullPath, $remainingQuota);

        $backup = Backup::create([
            'pc_id' => $pc->id,
            'parent_id' => $parent?->id,
            'file_name' => $fileName,
            'file_path' => $relativeSubPath,
            'file_size' => $size,
            'is_folder' => false,
            'file_type' => $extension ?? strtolower(pathinfo($fileName, PATHINFO_EXTENSION)),
        ]);

        $pc->increment('current_usage', $size);

        return $backup;
    }

    // ------------------------------------------------------------------ unggah per potongan

    public static function chunkDir(string $owner, string $uploadId): string
    {
        return storage_path('app/chunks/' . $owner . '/' . $uploadId);
    }

    /**
     * Potongan yang benar-benar diterima tidak boleh melebihi ukuran berkas yang diakui pengirim, dan total
     * potongan tertunda milik pengunggah tidak boleh melebihi $maxPending (sisa kuotanya). Tanpa ini, pengirim
     * bisa mengaku berkasnya kecil lalu memenuhi disk server.
     */
    public function assertChunkFits(string $owner, string $chunkDir, int $chunkIndex, int $chunkBytes, int $declaredSize, int $maxPending): void
    {
        $replaced = 'chunk_' . sprintf('%05d', $chunkIndex) . '.part';
        $thisUpload = $allUploads = $chunkBytes;
        clearstatcache();
        foreach (glob(storage_path('app/chunks/' . $owner) . '/*/*.part') ?: [] as $part) {
            $sameUpload = basename(dirname($part)) === basename($chunkDir);
            if ($sameUpload && basename($part) === $replaced) {
                continue; // potongan ini sedang dikirim ulang
            }
            $bytes = (int) @filesize($part);
            $allUploads += $bytes;
            $thisUpload += $sameUpload ? $bytes : 0;
        }
        if ($thisUpload > $declaredSize) {
            throw new StorageException('Total potongan melebihi file_size yang dikirim.');
        }
        if ($allUploads > $maxPending) {
            throw new StorageException('Potongan unggahan yang belum selesai melebihi sisa kuota. Selesaikan atau batalkan unggahan lain dahulu.');
        }
    }

    /** Simpan satu potongan. Mengembalikan true bila ini potongan terakhir (siap digabung). */
    public function saveChunk(string $chunkDir, int $chunkIndex, int $totalChunks, string $uploadedPath): bool
    {
        if (!file_exists($chunkDir)) {
            @mkdir($chunkDir, 0775, true);
        }
        $partPath = $chunkDir . '/chunk_' . sprintf('%05d', $chunkIndex) . '.part';
        if (!@move_uploaded_file($uploadedPath, $partPath)) {
            copy($uploadedPath, $partPath);
        }
        return $chunkIndex >= ($totalChunks - 1);
    }

    /**
     * Gabungkan semua potongan menjadi satu berkas sementara (streaming, hemat RAM).
     * Mengembalikan path berkas gabungan; pemanggil wajib menghapusnya.
     */
    public function assembleChunks(string $chunkDir, int $totalChunks, int $expectedSize): string
    {
        for ($i = 0; $i < $totalChunks; $i++) {
            if (!file_exists($chunkDir . '/chunk_' . sprintf('%05d', $i) . '.part')) {
                throw new StorageException("Kepingan berkas ke-{$i} hilang atau transmisi terputus. Silakan coba unggah ulang.");
            }
        }

        $assembled = $chunkDir . '/assembled_' . uniqid() . '.tmp';
        $out = fopen($assembled, 'wb');
        if (!$out) {
            throw new \RuntimeException('Gagal membuka buffer penyatuan berkas sementara di server.');
        }
        for ($i = 0; $i < $totalChunks; $i++) {
            $in = fopen($chunkDir . '/chunk_' . sprintf('%05d', $i) . '.part', 'rb');
            if ($in) {
                while (!feof($in)) {
                    $buffer = fread($in, 1048576);
                    if ($buffer !== false) {
                        fwrite($out, $buffer);
                    }
                }
                fclose($in);
            }
        }
        fclose($out);

        clearstatcache(true, $assembled);
        $size = filesize($assembled);
        if ($size !== $expectedSize) {
            @unlink($assembled);
            throw new StorageException("Integritas berkas tidak cocok. Ukuran aktual {$size} byte tidak sesuai {$expectedSize} byte.");
        }
        return $assembled;
    }

    public static function removeChunkDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }

    /** Hapus potongan yang tertinggal lebih dari 24 jam milik pengunggah ini. */
    public static function cleanupStaleChunks(string $owner): void
    {
        try {
            $base = storage_path('app/chunks/' . $owner);
            if (!is_dir($base)) {
                return;
            }
            foreach (glob($base . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
                if ((time() - filemtime($dir)) > 86400) {
                    self::removeChunkDirectory($dir);
                }
            }
        } catch (\Throwable) {
        }
    }

    /** Bersihkan potongan basi milik semua pengunggah (penjadwal), termasuk yang tidak pernah mengunggah lagi. */
    public static function cleanupAllStaleChunks(): void
    {
        foreach (glob(storage_path('app/chunks') . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            self::cleanupStaleChunks(basename($dir));
        }
    }

    public static function assembleLock(string $owner, string $uploadId)
    {
        return Cache::lock('chunk_assemble_' . $owner . '_' . $uploadId, 180);
    }

    // ------------------------------------------------------------------ folder, pindah, hapus

    public function createFolder(Pc $pc, string $name, ?Backup $parent): Backup
    {
        return Backup::create([
            'pc_id' => $pc->id,
            'parent_id' => $parent?->id,
            'file_name' => strtoupper($name),
            'is_folder' => true,
            'file_path' => 'folder',
            'file_size' => 0,
            'file_type' => 'folder',
        ]);
    }

    /** Apakah $folderId berada di dalam (atau sama dengan) $ancestorId. */
    public function isWithin(int $folderId, int $ancestorId): bool
    {
        $seen = [];
        $current = $folderId;
        while ($current && !isset($seen[$current])) {
            if ($current === $ancestorId) {
                return true;
            }
            $seen[$current] = true;
            $current = (int) (Backup::where('id', $current)->value('parent_id') ?? 0);
        }
        return false;
    }

    /** Hapus berkas, atau folder beserta seluruh isinya. Mengembalikan jumlah item yang dihapus. */
    public function deleteRecursively(Backup $item, Pc $pc): int
    {
        $count = 0;
        if ($item->is_folder) {
            foreach (Backup::where('parent_id', $item->id)->where('pc_id', $pc->id)->get() as $child) {
                $count += $this->deleteRecursively($child, $pc);
            }
        } else {
            $fullPath = storage_path('app/public/' . $item->file_path);
            if ($item->file_path && file_exists($fullPath)) {
                @unlink($fullPath);
            }
            $pc->decrement('current_usage', min((int) $item->file_size, (int) $pc->current_usage));
        }
        $item->delete();
        return $count + 1;
    }

    /** Sama persis dengan BackupController::formatBytes agar pesan web tidak berubah. */
    public static function formatBytes(int|float $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        for ($i = 0; $bytes > 1024 && $i < count($units) - 1; $i++) {
            $bytes /= 1024;
        }
        return round($bytes, 2) . ' ' . $units[$i];
    }
}
